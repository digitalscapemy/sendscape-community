<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SendLog;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\SendCore;
use App\Services\SesClient;
use App\Support\AttachmentFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * attachments[].path: fetched once at send time through the SSRF guard,
 * never stored, same budget and type rules as base64 content.
 */
class AttachmentPathTest extends TestCase
{
    use RefreshDatabase;

    private object $ses;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'files.example.com', 'cdn.example.com' => ['93.184.216.34'],
                    'internal.example.com' => ['10.0.0.5'],
                    default => [],
                };
            }
        });

        $this->ses = new class extends SesClient
        {
            public array $sentOptions = [];

            public function __construct() {}

            public function sendEmail(string $from, array $to, string $subject, ?string $html, ?string $text, ?string $replyTo = null, ?string $tenantName = null, ?array $headers = null, array $options = []): string
            {
                $this->sentOptions = $options;

                return 'fake-id';
            }
        };
        $this->app->instance(SesClient::class, $this->ses);

        Mail::fake();
        Cache::flush();

        $user = User::factory()->create();
        Domain::create([
            'user_id' => $user->id, 'domain' => 'example.com', 'verification_status' => 'verified',
            'dkim_status' => 'success', 'sending_enabled' => true, 'verified_at' => now(),
        ]);
        Sanctum::actingAs($user);
        $this->key = $this->postJson('/api/api-keys', ['name' => 'Test'])->assertCreated()->json('plaintext');
        $this->app['auth']->forgetGuards();
    }

    private function send(array $attachments)
    {
        return $this->withToken($this->key)->postJson('/v1/emails', [
            'from' => 'hi@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'html' => '<p>x</p>',
            'attachments' => $attachments,
        ]);
    }

    public function test_path_is_fetched_and_attached_with_the_response_type(): void
    {
        Http::fake(['https://files.example.com/*' => Http::response('%PDF-1.4 hello', 200, ['Content-Type' => 'application/pdf; charset=binary'])]);

        $this->send([['filename' => 'invoice.pdf', 'path' => 'https://files.example.com/inv.pdf']])->assertStatus(202);

        $sent = $this->ses->sentOptions['attachments'][0];
        $this->assertSame('%PDF-1.4 hello', $sent['content']);
        $this->assertSame('application/pdf', $sent['content_type']);
        $this->assertSame([['filename' => 'invoice.pdf', 'content_type' => 'application/pdf', 'size' => 14]], SendLog::first()->attachments);
    }

    public function test_path_and_content_mix_and_content_id_inlines(): void
    {
        Http::fake(['https://cdn.example.com/*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png'])]);

        $this->send([
            ['filename' => 'logo.png', 'path' => 'https://cdn.example.com/logo.png', 'content_id' => 'logo'],
            ['filename' => 'a.txt', 'content' => base64_encode('hello')],
        ])->assertStatus(202);

        $this->assertSame('logo', $this->ses->sentOptions['attachments'][0]['content_id']);
        $this->assertSame('hello', $this->ses->sentOptions['attachments'][1]['content']);
    }

    public function test_redirects_are_followed_and_rechecked(): void
    {
        Http::fake([
            'https://files.example.com/go' => Http::response('', 302, ['Location' => '/real.pdf']),
            'https://files.example.com/real.pdf' => Http::response('ok', 200),
            'https://files.example.com/evil' => Http::response('', 302, ['Location' => 'https://internal.example.com/x']),
        ]);

        $this->send([['filename' => 'a.pdf', 'path' => 'https://files.example.com/go']])->assertStatus(202);
        $this->assertSame('ok', $this->ses->sentOptions['attachments'][0]['content']);

        $this->send([['filename' => 'a.pdf', 'path' => 'https://files.example.com/evil']])
            ->assertStatus(422)->assertJsonPath('error', 'attachment_fetch_failed');
    }

    public function test_unsafe_urls_are_refused_without_a_request(): void
    {
        Http::fake();

        foreach ([
            'http://files.example.com/a.pdf',
            'https://internal.example.com/a.pdf',
            'https://user:pw@files.example.com/a.pdf',
            'https://169.254.169.254/latest/meta-data',
            'not a url',
        ] as $url) {
            $this->send([['filename' => 'a.pdf', 'path' => $url]])
                ->assertStatus(422)->assertJsonPath('error', 'attachment_fetch_failed');
        }

        Http::assertNothingSent();

        // Refusals are logged like every other rail, without any content.
        $this->assertSame(5, SendLog::where('status', 'rejected')->count());
        $this->assertStringStartsWith('attachment_fetch_failed', SendLog::first()->error);
    }

    public function test_paused_or_unverified_sends_never_fetch(): void
    {
        Http::fake();

        $this->withToken($this->key)->postJson('/v1/emails', [
            'from' => 'hi@unverified.com', 'to' => ['x@dest.com'], 'subject' => 's', 'html' => '<p>x</p>',
            'attachments' => [['filename' => 'a.pdf', 'path' => 'https://files.example.com/a.pdf']],
        ])->assertJsonPath('error', 'domain_not_verified');

        User::first()->forceFill(['is_paused' => true])->save();
        $this->send([['filename' => 'a.pdf', 'path' => 'https://files.example.com/a.pdf']])
            ->assertStatus(403)->assertJsonPath('error', 'account_paused');

        Http::assertNothingSent();
    }

    public function test_fetches_are_rate_limited_per_account(): void
    {
        Http::fake(['https://files.example.com/*' => Http::response('ok', 200)]);
        RateLimiter::clear('attachment-fetch:'.User::first()->id);

        for ($i = 0; $i < AttachmentFetcher::PER_MINUTE; $i++) {
            RateLimiter::hit('attachment-fetch:'.User::first()->id, 60);
        }

        $this->send([['filename' => 'a.pdf', 'path' => 'https://files.example.com/a.pdf']])
            ->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        Http::assertNothingSent();
    }

    public function test_non_2xx_and_empty_responses_are_refused(): void
    {
        Http::fake([
            'https://files.example.com/missing' => Http::response('nope', 404),
            'https://files.example.com/empty' => Http::response('', 200),
        ]);

        $this->send([['filename' => 'a.pdf', 'path' => 'https://files.example.com/missing']])
            ->assertStatus(422)->assertJsonPath('error', 'attachment_fetch_failed');
        $this->send([['filename' => 'a.pdf', 'path' => 'https://files.example.com/empty']])
            ->assertStatus(422)->assertJsonPath('error', 'attachment_fetch_failed');
    }

    public function test_oversize_download_is_cut_off(): void
    {
        $big = str_repeat('x', SendCore::MAX_ATTACHMENT_TOTAL_BYTES + 1);
        Http::fake(['https://files.example.com/*' => Http::response($big, 200)]);

        $this->send([['filename' => 'big.zip', 'path' => 'https://files.example.com/big.zip']])
            ->assertStatus(422)->assertJsonPath('error', 'attachments_too_large');
    }

    public function test_content_and_path_together_or_neither_is_a_validation_error(): void
    {
        Http::fake();

        $this->send([['filename' => 'a.txt', 'content' => base64_encode('x'), 'path' => 'https://files.example.com/a']])
            ->assertStatus(422)->assertJsonValidationErrors(['attachments.0.content']);
        $this->send([['filename' => 'a.txt']])
            ->assertStatus(422)->assertJsonValidationErrors(['attachments.0.content', 'attachments.0.path']);

        Http::assertNothingSent();
    }

    public function test_blocked_extension_is_refused_before_any_download(): void
    {
        Http::fake();

        $this->send([['filename' => 'setup.exe', 'path' => 'https://files.example.com/setup.exe']])
            ->assertStatus(422)->assertJsonPath('error', 'attachment_type_not_allowed');

        Http::assertNothingSent();
    }
}
