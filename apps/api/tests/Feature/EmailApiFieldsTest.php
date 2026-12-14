<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\Suppression;
use App\Models\User;
use App\Services\SesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Resend-shaped request fields on POST /v1/emails: cc, bcc, reply_to
 * lists, custom headers, attachments and tags.
 */
class EmailApiFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected string $key;

    protected SesClient $ses;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->ses = new class extends SesClient
        {
            public array $sentTo = [];

            public array $sentOptions = [];

            public int $calls = 0;

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->calls++;
                $this->sentTo = $to;
                $this->sentOptions = $options;

                return 'fake-'.$this->calls;
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        $this->user = User::factory()->create();
        Domain::create([
            'user_id' => $this->user->id,
            'domain' => 'example.com',
            'verification_status' => 'verified',
            'dkim_status' => 'success',
            'sending_enabled' => true,
            'verified_at' => now(),
        ]);
        Sanctum::actingAs($this->user);
        $this->key = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();
    }

    protected function send(array $payload)
    {
        return $this->withToken($this->key)->postJson('/v1/emails', $payload);
    }

    protected function payload(array $over = []): array
    {
        return array_merge(['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'subject' => 'Hi', 'text' => 'Hello'], $over);
    }

    public function test_scalar_cc_bcc_and_reply_to_are_accepted_and_reach_ses_as_lists(): void
    {
        $this->send($this->payload([
            'cc' => 'c@example.com',
            'bcc' => 'b@example.com',
            'reply_to' => 'r@example.com',
            'headers' => ['X-Entity-Ref-ID' => 'order-42'],
            'tags' => [['name' => 'category', 'value' => 'welcome']],
        ]))->assertStatus(202)->assertJsonStructure(['id', 'message_id', 'status']);

        $this->assertSame(['dest@example.com'], $this->ses->sentTo);
        $this->assertSame(['c@example.com'], $this->ses->sentOptions['cc']);
        $this->assertSame(['b@example.com'], $this->ses->sentOptions['bcc']);
        $this->assertSame(['r@example.com'], $this->ses->sentOptions['reply_to']);
        $this->assertSame(['X-Entity-Ref-ID' => 'order-42'], $this->ses->sentOptions['headers']);
        $this->assertSame([['name' => 'category', 'value' => 'welcome']], $this->ses->sentOptions['tags']);
    }

    public function test_field_errors_use_the_standard_validation_shape(): void
    {
        $this->send($this->payload(['cc' => ['ok@example.com', 'not-an-email']]))
            ->assertStatus(422)->assertJsonValidationErrors(['cc.1']);

        $this->send($this->payload(['reply_to' => array_fill(0, 11, 'r@example.com')]))
            ->assertStatus(422)->assertJsonValidationErrors(['reply_to']);

        $headers = [];
        for ($i = 0; $i < 11; $i++) {
            $headers["X-H-{$i}"] = 'v';
        }
        $this->send($this->payload(['headers' => $headers]))->assertStatus(422)->assertJsonValidationErrors(['headers']);

        $this->send($this->payload(['tags' => array_fill(0, 11, ['name' => 'a', 'value' => 'b'])]))
            ->assertStatus(422)->assertJsonValidationErrors(['tags']);

        $this->send($this->payload(['attachments' => [['filename' => 'a.txt']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['attachments.0.content']);

        $this->assertSame(0, $this->ses->calls);
    }

    public function test_the_recipient_cap_counts_cc_and_bcc_before_any_log_row_is_written(): void
    {
        $to = array_map(fn ($i) => "t{$i}@dest.com", range(1, 30));
        $cc = array_map(fn ($i) => "c{$i}@dest.com", range(1, 20));

        $this->send($this->payload(['to' => $to, 'cc' => $cc]))->assertStatus(202);
        $this->send($this->payload(['to' => $to, 'cc' => $cc, 'bcc' => ['x@dest.com']]))
            ->assertStatus(422)->assertJsonPath('error', 'too_many_recipients');

        $this->assertSame(1, SendLog::count());
    }

    public function test_a_suppressed_bcc_is_refused(): void
    {
        Suppression::create(['user_id' => $this->user->id, 'address' => 'hidden@dest.com', 'reason' => 'bounce']);

        $this->send($this->payload(['bcc' => ['hidden@dest.com']]))
            ->assertStatus(422)->assertJsonPath('error', 'recipient_suppressed');
    }

    public function test_reserved_header_names_and_list_shaped_headers_are_refused(): void
    {
        $this->send($this->payload(['headers' => ['From' => 'spoof@evil.example']]))
            ->assertStatus(422)->assertJsonPath('error', 'invalid_header');

        $this->send($this->payload(['headers' => ['X-A: 1', 'X-B: 2']]))
            ->assertStatus(422)->assertJsonPath('error', 'invalid_header');

        $this->send($this->payload(['headers' => ['List-Unsubscribe' => '<https://example.com/u>']]))->assertStatus(202);
        $this->assertSame(['List-Unsubscribe' => '<https://example.com/u>'], $this->ses->sentOptions['headers']);
    }

    public function test_tags_must_use_the_ses_charset(): void
    {
        $this->send($this->payload(['tags' => [['name' => 'bad name!', 'value' => 'x']]]))
            ->assertStatus(422)->assertJsonPath('error', 'invalid_tag');
    }

    public function test_the_send_plane_tag_name_is_reserved(): void
    {
        // `sl` is the send log id the send plane's Lambda stamps on its sends.
        $this->send($this->payload(['tags' => [['name' => 'SL', 'value' => '123']]]))
            ->assertStatus(422)->assertJsonPath('error', 'invalid_tag');
    }

    public function test_attachments_are_decoded_type_checked_and_inlined_by_content_id(): void
    {
        $this->send($this->payload(['attachments' => [
            ['filename' => 'logo.png', 'content' => base64_encode('PNGDATA'), 'content_type' => 'image/png', 'content_id' => 'logo'],
        ]]))->assertStatus(202);

        $sent = $this->ses->sentOptions['attachments'][0];
        $this->assertSame('PNGDATA', $sent['content']);
        $this->assertSame('logo', $sent['content_id']);
        $this->assertSame([['filename' => 'logo.png', 'content_type' => 'image/png', 'size' => 7]], SendLog::first()->attachments);

        $this->send($this->payload(['attachments' => [['filename' => 'invoice.pdf.exe', 'content' => base64_encode('x')]]]))
            ->assertStatus(422)->assertJsonPath('error', 'attachment_type_not_allowed');

        $this->send($this->payload(['attachments' => [['filename' => 'a.txt', 'content' => 'not base64!!']]]))
            ->assertStatus(422)->assertJsonPath('error', 'invalid_attachment');
    }

    public function test_missing_body_is_still_refused_with_its_code(): void
    {
        $this->send(['from' => 'hi@example.com', 'to' => ['dest@example.com'], 'subject' => 'Hi'])
            ->assertStatus(422)->assertJsonPath('error', 'missing_body');
    }
}
