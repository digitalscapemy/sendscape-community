<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactUnsubscribe;
use App\Models\User;
use App\Services\AccountPurger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * An opt-out survives its contact being deleted: delete + re-import (or
 * re-add) must never put someone who unsubscribed back on the list.
 */
class ContactUnsubscribeMemoryTest extends TestCase
{
    use RefreshDatabase;

    protected function owner(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    protected function unsubscribedContact(User $user, string $email = 'gone@example.com'): Contact
    {
        $contact = $user->contacts()->create(['email' => $email]);
        $contact->markUnsubscribed();

        return $contact->fresh();
    }

    public function test_delete_then_reimport_keeps_the_opt_out(): void
    {
        $user = $this->owner();
        $contact = $this->unsubscribedContact($user);
        $when = $contact->unsubscribed_at;

        $this->deleteJson("/api/contacts/{$contact->id}")->assertOk();

        $this->postJson('/api/contacts/import', ['contacts' => [
            ['email' => 'Gone@Example.com'],
            ['email' => 'new@example.com'],
        ]])->assertOk()->assertJsonPath('data.imported', 2);

        $back = $user->contacts()->where('email', 'gone@example.com')->sole();
        $this->assertFalse($back->isSubscribed());
        $this->assertEquals($when->toDateTimeString(), $back->unsubscribed_at->toDateTimeString(), 'original opt-out time');
        $this->assertTrue($user->contacts()->where('email', 'new@example.com')->sole()->isSubscribed());
    }

    public function test_delete_then_add_by_hand_keeps_the_opt_out(): void
    {
        $user = $this->owner();
        $contact = $this->unsubscribedContact($user);
        $this->deleteJson("/api/contacts/{$contact->id}")->assertOk();

        $this->postJson('/api/contacts', ['email' => 'gone@example.com'])->assertCreated();

        $this->assertFalse($user->contacts()->where('email', 'gone@example.com')->sole()->isSubscribed());
    }

    public function test_deleting_a_subscribed_contact_remembers_nothing(): void
    {
        $user = $this->owner();
        $contact = $user->contacts()->create(['email' => 'fine@example.com']);

        $this->deleteJson("/api/contacts/{$contact->id}")->assertOk();

        $this->assertSame(0, ContactUnsubscribe::count());
    }

    public function test_an_explicit_resubscribe_lifts_the_memory_and_is_audited(): void
    {
        $user = $this->owner();
        $contact = $this->unsubscribedContact($user);
        $this->deleteJson("/api/contacts/{$contact->id}")->assertOk();
        $this->postJson('/api/contacts', ['email' => 'gone@example.com'])->assertCreated();
        $back = $user->contacts()->where('email', 'gone@example.com')->sole();

        $this->patchJson("/api/contacts/{$back->id}", ['subscribed' => true])->assertOk();

        $this->assertSame(0, ContactUnsubscribe::count());
        $this->assertDatabaseHas('security_events', ['event' => 'contact.resubscribed', 'user_id' => $user->id]);
    }

    public function test_one_account_never_inherits_another_accounts_opt_outs(): void
    {
        $other = User::factory()->create();
        $contact = $this->unsubscribedContact($other);
        ContactUnsubscribe::rememberFor($contact);

        $user = $this->owner();
        $this->postJson('/api/contacts', ['email' => 'gone@example.com'])->assertCreated();

        $this->assertTrue($user->contacts()->where('email', 'gone@example.com')->sole()->isSubscribed());
    }

    public function test_purging_the_account_drops_its_remembered_opt_outs(): void
    {
        $user = User::factory()->create();
        ContactUnsubscribe::rememberFor($this->unsubscribedContact($user));

        app(AccountPurger::class)->purge($user);

        $this->assertSame(0, ContactUnsubscribe::where('user_id', $user->id)->count());
    }
}
