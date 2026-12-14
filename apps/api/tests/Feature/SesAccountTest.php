<?php

namespace Tests\Feature;

use App\Models\SesAccount;
use App\Models\User;
use App\Services\SesClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SesAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ses.region' => 'ap-southeast-1',
            'ses_regions.regions' => [
                'ap-southeast-1' => ['label' => 'Singapore', 'flag' => 'SG', 'sns_topic_arn' => null],
                'us-east-1' => ['label' => 'North Virginia', 'flag' => 'US', 'sns_topic_arn' => null],
            ],
        ]);

        $this->app->instance(SesClient::class, new class extends SesClient
        {
            public function __construct() {}

            public function accountSnapshot(): array
            {
                $key = $this->credentials['key'] ?? 'ENV';
                if ($key === 'AKIABADBADBADBAD1234') {
                    throw new AwsException('denied', new Command('GetAccount'), ['code' => 'InvalidClientTokenId', 'message' => 'The security token included in the request is invalid.']);
                }

                return [
                    'enforcement' => $this->region() === 'us-east-1' && $key === 'ENV' ? 'SHUTDOWN' : 'HEALTHY',
                    'production' => true,
                    'sending_enabled' => ! ($this->region() === 'us-east-1' && $key === 'ENV'),
                    'max_send_rate' => 50.0,
                    'max_24h_send' => 100000.0,
                    'sent_24h' => 12.0,
                ];
            }
        });

        Sanctum::actingAs(User::factory()->superadmin()->create());
    }

    public function test_the_main_account_is_listed_and_checked_per_region(): void
    {
        $main = SesAccount::where('is_default', true)->firstOrFail();
        $this->assertTrue($main->uses_env_credentials);

        $this->postJson("/api/superadmin/ses-accounts/{$main->id}/check")
            ->assertOk()
            ->assertJsonPath('data.last_check.ap-southeast-1.enforcement', 'HEALTHY')
            ->assertJsonPath('data.last_check.us-east-1.enforcement', 'SHUTDOWN')
            ->assertJsonPath('data.last_check.us-east-1.sending_enabled', false);
    }

    public function test_a_new_account_stores_its_keys_encrypted_and_never_returns_them(): void
    {
        $res = $this->postJson('/api/superadmin/ses-accounts', [
            'name' => 'Probation',
            'aws_account_id' => '111122223333',
            'purpose' => 'probation',
            'access_key_id' => 'AKIAGOODGOODGOOD5678',
            'secret_access_key' => str_repeat('s', 40),
        ])->assertCreated()
            ->assertJsonPath('data.access_key_hint', '…5678')
            ->assertJsonPath('data.has_keys', true)
            ->assertJsonPath('data.last_check.us-east-1.enforcement', 'HEALTHY');

        $this->assertStringNotContainsString('AKIAGOODGOODGOOD5678', $res->getContent());
        $this->assertStringNotContainsString(str_repeat('s', 40), $res->getContent());

        $raw = \DB::table('ses_accounts')->where('name', 'Probation')->value('access_key_id');
        $this->assertNotSame('AKIAGOODGOODGOOD5678', $raw);
    }

    public function test_bad_keys_show_as_a_failed_check(): void
    {
        $this->postJson('/api/superadmin/ses-accounts', [
            'name' => 'Typo',
            'access_key_id' => 'AKIABADBADBADBAD1234',
            'secret_access_key' => str_repeat('x', 40),
        ])->assertCreated()
            ->assertJsonPath('data.last_check.ap-southeast-1.ok', false)
            ->assertJsonPath('data.last_check.ap-southeast-1.error', 'InvalidClientTokenId');
    }

    public function test_a_blank_secret_on_edit_keeps_the_stored_one(): void
    {
        $account = SesAccount::create(['name' => 'Two', 'access_key_id' => 'AKIAGOODGOODGOOD5678', 'secret_access_key' => str_repeat('s', 40)]);

        $this->patchJson("/api/superadmin/ses-accounts/{$account->id}", ['name' => 'Two renamed', 'secret_access_key' => ''])
            ->assertOk()->assertJsonPath('data.name', 'Two renamed');

        $this->assertSame(str_repeat('s', 40), $account->fresh()->secret_access_key);
    }

    public function test_the_main_account_cannot_be_deleted_but_others_can(): void
    {
        $main = SesAccount::where('is_default', true)->firstOrFail();
        $this->deleteJson("/api/superadmin/ses-accounts/{$main->id}")->assertStatus(409);

        $other = SesAccount::create(['name' => 'Two', 'access_key_id' => 'AKIAGOODGOODGOOD5678', 'secret_access_key' => str_repeat('s', 40)]);
        $this->deleteJson("/api/superadmin/ses-accounts/{$other->id}")->assertOk();
        $this->assertNull(SesAccount::find($other->id));
    }

    public function test_customers_cannot_reach_it(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/superadmin/ses-accounts')->assertForbidden();
    }
}
