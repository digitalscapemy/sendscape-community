<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\ContactSegment;
use App\Models\Domain;
use App\Models\Membership;
use App\Models\SendLog;
use App\Models\SmtpCredential;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * IDOR probe: an attacker with their own valid account walks every dashboard
 * route that takes an id and points it at the VICTIM's rows. Every call must
 * be a 404 (indistinguishable from a missing id) and the victim's rows must
 * survive untouched.
 *
 * AccountIsolationTest covers the list endpoints and the account header; this
 * covers guessing someone else's id in the path or body.
 */
class CrossAccountIdorProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_attacker_cannot_reach_another_accounts_rows_by_id(): void
    {
        Mail::fake();

        $victim = User::factory()->create();
        Membership::createOwner($victim);
        $attacker = User::factory()->create();
        Membership::createOwner($attacker);

        $domain = Domain::create(['user_id' => $victim->id, 'domain' => 'victim.test', 'verification_status' => 'verified', 'dkim_status' => 'success']);
        ApiKey::mint($victim, 'victim key');
        $apiKey = ApiKey::where('user_id', $victim->id)->firstOrFail();
        SmtpCredential::mint($victim, 'victim smtp');
        $smtp = SmtpCredential::where('user_id', $victim->id)->firstOrFail();
        $log = SendLog::create(['user_id' => $victim->id, 'from_address' => 'a@victim.test', 'to_address' => 'b@victim.test', 'subject' => 's', 'channel' => 'api', 'status' => 'accepted']);
        $suppression = Suppression::create(['user_id' => $victim->id, 'address' => 'x@victim.test', 'reason' => 'bounce']);
        $contact = Contact::create(['user_id' => $victim->id, 'email' => 'c@victim.test']);
        $group = ContactGroup::create(['user_id' => $victim->id, 'name' => 'victim group']);
        $segment = ContactSegment::create(['user_id' => $victim->id, 'name' => 'victim seg', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'subscribed', 'op' => 'is_subscribed']]]]);
        WebhookEndpoint::mint($victim, 'https://hooks.victim.test/x', ['email.sent']);
        $hook = WebhookEndpoint::where('user_id', $victim->id)->firstOrFail();
        $broadcast = Broadcast::create(['user_id' => $victim->id, 'status' => 'draft', 'from_address' => 'n@victim.test', 'subject' => 'Hi', 'audience_type' => 'all']);
        $victimSeat = Membership::where('account_user_id', $victim->id)->firstOrFail();

        $probes = [
            ['GET', "/api/domains/{$domain->id}"],
            ['GET', "/api/domains/{$domain->id}/domain-connect"],
            ['GET', "/api/domains/{$domain->id}/bimi"],
            ['PATCH', "/api/domains/{$domain->id}", ['track_opens' => true]],
            ['POST', "/api/domains/{$domain->id}/verify"],
            ['PATCH', "/api/domains/{$domain->id}/bimi", ['vmc_url' => null]],
            ['DELETE', "/api/domains/{$domain->id}/bimi/logo"],
            ['DELETE', "/api/domains/{$domain->id}"],
            ['GET', "/api/send-logs/{$log->id}"],
            ['GET', "/api/broadcasts/{$broadcast->id}"],
            ['GET', "/api/broadcasts/{$broadcast->id}/recipients"],
            ['GET', "/api/broadcasts/{$broadcast->id}/preview"],
            ['PATCH', "/api/broadcasts/{$broadcast->id}", ['subject' => 'pwned']],
            ['POST', "/api/broadcasts/{$broadcast->id}/test"],
            ['POST', "/api/broadcasts/{$broadcast->id}/send"],
            ['POST', "/api/broadcasts/{$broadcast->id}/cancel"],
            ['DELETE', "/api/broadcasts/{$broadcast->id}"],
            ['DELETE', "/api/api-keys/{$apiKey->id}"],
            ['DELETE', "/api/smtp-credentials/{$smtp->id}"],
            ['GET', "/api/webhooks/{$hook->id}/deliveries"],
            ['PATCH', "/api/webhooks/{$hook->id}", ['description' => 'pwned']],
            ['POST', "/api/webhooks/{$hook->id}/test"],
            ['POST', "/api/webhooks/{$hook->id}/rotate-secret"],
            ['DELETE', "/api/webhooks/{$hook->id}"],
            ['DELETE', "/api/suppressions/{$suppression->id}"],
            ['PATCH', "/api/contacts/{$contact->id}", ['first_name' => 'pwned']],
            ['DELETE', "/api/contacts/{$contact->id}"],
            ['PATCH', "/api/contact-groups/{$group->id}", ['name' => 'pwned']],
            ['DELETE', "/api/contact-groups/{$group->id}"],
            ['PATCH', "/api/segments/{$segment->id}", ['name' => 'pwned']],
            ['DELETE', "/api/segments/{$segment->id}"],
            ['DELETE', "/api/team/members/{$victimSeat->id}"],
            ['PATCH', "/api/team/members/{$victimSeat->id}", ['role' => 'viewer']],
        ];

        $leaks = [];

        foreach ($probes as $probe) {
            [$method, $uri] = $probe;
            $this->app['auth']->forgetGuards();
            Sanctum::actingAs($attacker);
            $status = $this->json($method, $uri, $probe[2] ?? [])->status();

            // 404, never 403: a 403 confirms the id exists in someone else's account.
            if ($status !== 404) {
                $leaks[] = "{$method} {$uri} => {$status}";
            }
        }

        $this->assertSame([], $leaks, "Cross-account requests not refused:\n".implode("\n", $leaks));

        // Control: the refusals above are the ownership check, not some other gate -
        // the victim reaches the very same rows.
        foreach (["/api/domains/{$domain->id}", "/api/send-logs/{$log->id}", "/api/broadcasts/{$broadcast->id}", "/api/webhooks/{$hook->id}/deliveries"] as $uri) {
            $this->app['auth']->forgetGuards();
            Sanctum::actingAs($victim);
            $this->getJson($uri)->assertOk();
        }

        // Body ids: attaching the victim's group/segment to the attacker's own rows.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($attacker);
        $mine = Contact::create(['user_id' => $attacker->id, 'email' => 'me@attacker.test']);
        $this->patchJson("/api/contacts/{$mine->id}", ['group_ids' => [$group->id]])->assertOk();
        $this->assertSame(0, $mine->groups()->count(), 'victim group attached to attacker contact');

        // Nothing of the victim's changed.
        $this->assertNotNull($domain->fresh());
        $this->assertSame('Hi', $broadcast->fresh()->subject);
        $this->assertNull($contact->fresh()->first_name);
        $this->assertSame('victim group', $group->fresh()->name);
        $this->assertSame('victim seg', $segment->fresh()->name);
        $this->assertNotNull($apiKey->fresh());
        $this->assertNotNull($smtp->fresh());
        $this->assertNotNull($hook->fresh());
        $this->assertNotNull($suppression->fresh());
    }
}
