<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactPropertiesTest extends TestCase
{
    use RefreshDatabase;

    protected function actingUser(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_properties_round_trip_and_an_empty_map_reads_as_an_object(): void
    {
        $this->actingUser();

        $id = $this->postJson('/api/contacts', ['email' => 'ana@dest.com', 'properties' => ['city' => ' Kuala Lumpur ', 'plan' => 'pro', 'blank' => '', 'gone' => null]])
            ->assertStatus(201)
            ->assertJsonPath('data.properties.city', 'Kuala Lumpur')
            ->assertJsonPath('data.properties.plan', 'pro')
            ->assertJsonMissingPath('data.properties.blank')
            ->json('data.id');

        $this->assertSame(['city' => 'Kuala Lumpur', 'plan' => 'pro'], Contact::find($id)->properties);

        // Update replaces the whole map ...
        $this->patchJson("/api/contacts/{$id}", ['properties' => ['tier' => 'gold']])
            ->assertOk()->assertJsonPath('data.properties', ['tier' => 'gold']);
        // ... a PATCH that does not mention it leaves it alone ...
        $this->patchJson("/api/contacts/{$id}", ['first_name' => 'Ana'])
            ->assertOk()->assertJsonPath('data.properties.tier', 'gold');
        // ... and {} clears it to NULL.
        $this->patchJson("/api/contacts/{$id}", ['properties' => []])->assertOk();
        $this->assertNull(Contact::find($id)->properties);
        $this->assertStringContainsString('"properties":{}', $this->getJson('/api/contacts')->getContent());
    }

    public function test_the_map_is_validated(): void
    {
        $this->actingUser();
        $base = ['email' => 'x@dest.com'];

        $this->postJson('/api/contacts', $base + ['properties' => ['City' => 'KL']])->assertStatus(422);
        $this->postJson('/api/contacts', $base + ['properties' => ['first_name' => 'shadow']])->assertStatus(422)
            ->assertJsonFragment(['"first_name" is a built-in field - set it on the contact itself.']);
        $this->postJson('/api/contacts', $base + ['properties' => ['city' => str_repeat('x', 256)]])->assertStatus(422);
        $this->postJson('/api/contacts', $base + ['properties' => ['city' => ['nested']]])->assertStatus(422);
        $this->postJson('/api/contacts', $base + ['properties' => ['a']])->assertStatus(422);
        $tooMany = [];
        for ($i = 0; $i < 21; $i++) {
            $tooMany["k{$i}"] = 'v';
        }
        $this->postJson('/api/contacts', $base + ['properties' => $tooMany])->assertStatus(422);
        $this->assertDatabaseCount('contacts', 0);
    }

    public function test_import_stores_properties_through_the_bulk_path_and_sanitises_leniently(): void
    {
        $user = $this->actingUser();

        $this->postJson('/api/contacts/import', ['contacts' => [
            ['email' => 'a@dest.com', 'properties' => ['city' => 'KL', 'Bad Key' => 'dropped', 'email' => 'shadow', 'long' => str_repeat('y', 300)]],
            ['email' => 'b@dest.com'],
        ]])->assertOk()->assertJsonPath('data.imported', 2);

        $a = $user->contacts()->where('email', 'a@dest.com')->first();
        $this->assertSame('KL', $a->properties['city']);
        $this->assertArrayNotHasKey('Bad Key', $a->properties);
        $this->assertArrayNotHasKey('email', $a->properties);
        $this->assertSame(255, mb_strlen($a->properties['long']));
        $this->assertNull($user->contacts()->where('email', 'b@dest.com')->first()->properties);
    }

    public function test_property_keys_are_distinct_sorted_and_scoped_to_the_account(): void
    {
        $user = $this->actingUser();
        $user->contacts()->create(['email' => 'a@dest.com', 'properties' => ['plan' => 'pro', 'city' => 'KL']]);
        $user->contacts()->create(['email' => 'b@dest.com', 'properties' => ['city' => 'JB']]);
        $user->contacts()->create(['email' => 'c@dest.com']);
        User::factory()->create()->contacts()->create(['email' => 'z@dest.com', 'properties' => ['zzz' => '1']]);

        $this->getJson('/api/contacts/property-keys')->assertOk()->assertExactJson(['data' => ['city', 'plan']]);
    }
}
