<?php

namespace Tests\Feature\Mcp;

use App\Jobs\PrepareBroadcast;
use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\DnsLookup;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * The tools themselves, called over /mcp with a full-access key. The rules
 * live in the dashboard controllers and services they share, so these pin
 * that the MCP path reaches them - above all that the two-step confirmation
 * really changes nothing until confirm=true.
 */
class McpToolsTest extends McpTestCase
{
    private User $user;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        [, $this->key] = ApiKey::mint($this->user, 'agent');
    }

    private function use(string $tool, array $args = [])
    {
        return $this->callTool($this->key, $tool, $args)->assertOk();
    }

    public function test_batch_send_validates_everything_first(): void
    {
        $this->verifiedDomain($this->user);

        $this->use('send_batch_emails', ['emails' => [
            ['from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 'One', 'text' => 'hi'],
            ['from' => 'a@example.com', 'to' => ['not-an-email'], 'subject' => 'Two', 'text' => 'hi'],
        ]])->assertJsonPath('result.isError', true)->assertSee('batch_validation_failed');
        $this->assertSame(0, $this->user->sendLogs()->count());

        $this->use('send_batch_emails', ['emails' => [
            ['from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 'One', 'text' => 'hi'],
            ['from' => 'a@example.com', 'to' => ['y@dest.com'], 'subject' => 'Two', 'text' => 'hi'],
        ]])->assertJsonPath('result.isError', false)->assertJsonCount(2, 'result.structuredContent.results');
        $this->assertSame(2, $this->user->sendLogs()->count());
    }

    public function test_an_unverified_from_is_refused_with_the_rail_code(): void
    {
        $this->use('send_email', ['from' => 'a@nowhere.com', 'to' => ['x@dest.com'], 'subject' => 's', 'text' => 't'])
            ->assertJsonPath('result.isError', true)
            ->assertSee('domain_not_verified');
    }

    public function test_send_email_fetches_attachment_path_and_refuses_unsafe_ones(): void
    {
        $this->verifiedDomain($this->user);
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return $host === 'files.example.com' ? ['93.184.216.34'] : ['10.0.0.5'];
            }
        });
        Http::fake(['https://files.example.com/*' => Http::response('%PDF', 200, ['Content-Type' => 'application/pdf'])]);

        $base = ['from' => 'a@example.com', 'to' => ['x@dest.com'], 'subject' => 's', 'html' => '<img src="cid:logo">'];

        $this->use('send_email', $base + ['attachments' => [
            ['filename' => 'invoice.pdf', 'path' => 'https://files.example.com/inv.pdf'],
            ['filename' => 'logo.png', 'content' => base64_encode('PNG'), 'content_type' => 'image/png', 'content_id' => 'logo'],
        ]])->assertJsonPath('result.isError', false);
        $this->assertSame('application/pdf', $this->user->sendLogs()->first()->attachments[0]['content_type']);

        $this->use('send_email', $base + ['attachments' => [
            ['filename' => 'x.pdf', 'path' => 'https://intranet.example.com/x.pdf'],
        ]])->assertJsonPath('result.isError', true)->assertSee('attachment_fetch_failed');
    }

    public function test_overview_and_stats(): void
    {
        $this->use('get_account_overview')
            ->assertJsonPath('result.structuredContent.connected_as', 'api_key')
            ->assertJsonPath('result.structuredContent.quota.day.limit', $this->user->effectiveDailyLimit());

        $this->use('get_send_stats', ['range' => '7'])
            ->assertJsonPath('result.isError', false)
            ->assertJsonCount(7, 'result.structuredContent.days');
    }

    public function test_contacts_add_list_update_and_two_step_delete(): void
    {
        $group = $this->use('create_contact_group', ['name' => 'Newsletter'])->json('result.structuredContent.id');

        $this->use('add_contacts', [
            'contacts' => [['email' => 'Ana@Dest.com', 'first_name' => 'Ana'], ['email' => 'bad']],
            'group_ids' => [$group],
        ])->assertJsonPath('result.structuredContent.imported', 1)
            ->assertJsonPath('result.structuredContent.invalid', 1);

        $this->use('list_contacts', ['group_id' => $group])
            ->assertJsonPath('result.structuredContent.total', 1)
            ->assertJsonPath('result.structuredContent.contacts.0.email', 'ana@dest.com');

        $this->use('update_contact', ['email' => 'ana@dest.com', 'subscribed' => false])
            ->assertJsonPath('result.isError', false);
        $this->assertNotNull($this->user->contacts()->sole()->unsubscribed_at);

        // Step one changes nothing.
        $this->use('delete_contact', ['email' => 'ana@dest.com'])
            ->assertJsonPath('result.structuredContent.confirmation_required', true);
        $this->assertSame(1, $this->user->contacts()->count());

        $this->use('delete_contact', ['email' => 'ana@dest.com', 'confirm' => true])->assertJsonPath('result.isError', false);
        $this->assertSame(0, $this->user->contacts()->count());
    }

    public function test_the_contact_limit_still_applies(): void
    {
        $this->user->forceFill(['contact_limit' => 1])->save();

        $this->use('add_contacts', ['contacts' => [['email' => 'a@dest.com'], ['email' => 'b@dest.com']]])
            ->assertJsonPath('result.structuredContent.imported', 1)
            ->assertJsonPath('result.structuredContent.skipped_over_limit', 1);
    }

    public function test_a_broadcast_is_drafted_previewed_and_only_sent_after_confirm(): void
    {
        Queue::fake();
        $this->verifiedDomain($this->user);
        $this->user->contacts()->create(['email' => 'a@dest.com']);
        $this->user->contacts()->create(['email' => 'b@dest.com']);

        $id = $this->use('create_broadcast', [
            'from_address' => 'news@example.com', 'subject' => 'Launch', 'html' => '<p>Hi {{first_name|there}}</p>', 'audience_type' => 'all',
        ])->assertJsonPath('result.structuredContent.status', 'draft')->json('result.structuredContent.id');

        $this->use('send_broadcast', ['broadcast_id' => $id])
            ->assertJsonPath('result.structuredContent.confirmation_required', true)
            ->assertJsonPath('result.structuredContent.preview.recipients', 2);
        Queue::assertNothingPushed();
        $this->assertSame('draft', Broadcast::find($id)->status);

        $this->use('send_broadcast', ['broadcast_id' => $id, 'confirm' => true])
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.status', 'sending');
        Queue::assertPushed(PrepareBroadcast::class);

        // Already sent: the dashboard's own rule answers.
        $this->use('update_broadcast', ['broadcast_id' => $id, 'subject' => 'Changed'])
            ->assertJsonPath('result.isError', true)
            ->assertSee('Only drafts can be edited');
    }

    public function test_listing_broadcasts_leaves_bodies_out(): void
    {
        $this->user->broadcasts()->create(['subject' => 'Big', 'html' => str_repeat('x', 5000), 'audience_type' => 'all']);

        $broadcast = $this->use('list_broadcasts')->json('result.structuredContent.broadcasts.0');
        $this->assertSame('Big', $broadcast['subject']);
        $this->assertArrayNotHasKey('html', $broadcast);
    }

    public function test_suppressions_add_list_and_two_step_remove(): void
    {
        $this->use('add_suppression', ['address' => 'Stop@Dest.com'])->assertJsonPath('result.structuredContent.address', 'stop@dest.com');
        $this->use('list_suppressions')->assertJsonPath('result.structuredContent.total', 1);

        $this->use('remove_suppression', ['address' => 'stop@dest.com'])
            ->assertJsonPath('result.structuredContent.confirmation_required', true);
        $this->assertSame(1, $this->user->suppressions()->count());

        $this->use('remove_suppression', ['address' => 'stop@dest.com', 'confirm' => true])->assertJsonPath('result.isError', false);
        $this->assertSame(0, $this->user->suppressions()->count());
    }

    public function test_webhooks_create_with_one_time_secret_ssrf_guard_and_two_step_delete(): void
    {
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function addresses(string $host): array
            {
                return $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];
            }
        });
        $this->user->forceFill(['webhook_limit' => 2])->save();

        $created = $this->use('create_webhook', ['url' => 'https://hooks.example.com/in', 'events' => ['email.delivered']])
            ->assertJsonPath('result.isError', false);
        $this->assertStringStartsWith('whsec_', (string) $created->json('result.structuredContent.secret'));

        $this->use('create_webhook', ['url' => 'https://internal.example.com/in', 'events' => ['email.delivered']])
            ->assertJsonPath('result.isError', true);

        $id = WebhookEndpoint::sole()->id;
        $this->use('delete_webhook', ['webhook_id' => $id])->assertJsonPath('result.structuredContent.confirmation_required', true);
        $this->assertSame(1, WebhookEndpoint::count());

        $this->use('delete_webhook', ['webhook_id' => $id, 'confirm' => true])->assertJsonPath('result.isError', false);
        $this->assertSame(0, WebhookEndpoint::count());
    }
}
