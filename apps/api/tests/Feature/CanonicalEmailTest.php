<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\AccountPurger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CanonicalEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function signup(string $email): TestResponse
    {
        return $this->postJson('/api/auth/register', ['accept_terms' => true,
            'name' => 'Ali Bakar',
            'email' => $email,
            'password' => 'password1234',
        ]);
    }

    /** @return array<string, array{string}> */
    public static function variations(): array
    {
        return [
            'plus tag' => ['alibakar+promo@gmail.com'],
            'gmail dots' => ['ali.bakar@gmail.com'],
            'upper case' => ['ALIBAKAR@gmail.com'],
            'googlemail' => ['alibakar@googlemail.com'],
        ];
    }

    #[DataProvider('variations')]
    public function test_a_variation_of_an_existing_address_is_refused(string $variation): void
    {
        $this->signup('alibakar@gmail.com')->assertCreated();

        $this->signup($variation)->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'The email has already been taken.');

        $this->assertSame(1, User::count());
    }

    public function test_the_error_appears_once(): void
    {
        $this->signup('alibakar@gmail.com')->assertCreated();

        $this->signup('alibakar@gmail.com')->assertStatus(422)->assertJsonCount(1, 'errors.email');
    }

    public function test_a_plus_tag_on_a_custom_domain_is_also_one_person(): void
    {
        $this->signup('ali@corp.com')->assertCreated();

        $this->signup('ali+two@corp.com')->assertStatus(422);
    }

    public function test_dots_only_collapse_on_gmail(): void
    {
        $this->signup('a.li@corp.com')->assertCreated();

        $this->signup('ali@corp.com')->assertCreated();
    }

    public function test_a_google_signup_on_an_alias_is_refused_and_not_linked(): void
    {
        Setting::set('google.client_id', 'db-id.apps.googleusercontent.com');
        Setting::set('google.client_secret', 'db-secret');
        Setting::set('google.enabled', '1');

        $existing = User::factory()->create(['email' => 'alibakar@gmail.com', 'password' => null]);

        $provider = Mockery::mock(GoogleProvider::class);
        Socialite::shouldReceive('buildProvider')->andReturn($provider);
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn((new SocialiteUser)->map([
            'id' => 'google-uid-123',
            'name' => 'Ali',
            'nickname' => null,
            'email' => 'ali.bakar@gmail.com',
            'avatar' => null,
        ])->setRaw(['email_verified' => true]));

        $response = $this->get('/api/auth/google/callback'.$this->signupState());

        $response->assertRedirect();
        $this->assertStringContainsString('error=email-in-use', (string) $response->headers->get('Location'));
        $this->assertSame(1, User::count());
        $this->assertNull($existing->refresh()->google_id);
    }

    public function test_a_purge_frees_the_address(): void
    {
        $this->signup('alibakar@gmail.com')->assertCreated();

        app(AccountPurger::class)->purge(User::where('email', 'alibakar@gmail.com')->firstOrFail());

        $this->signup('ali.bakar@gmail.com')->assertCreated();
    }

    public function test_two_racing_signups_get_a_422_not_a_500(): void
    {
        // Lands after validation has passed and before this request's insert.
        User::creating(function (User $user) {
            if ($user->email === 'alibakar@gmail.com') {
                DB::table('users')->insert([
                    'name' => 'Racer',
                    'email' => 'ali.bakar@gmail.com',
                    'email_canonical' => 'alibakar@gmail.com',
                    'password' => 'x',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $this->signup('alibakar@gmail.com')->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'The email has already been taken.');
    }

    public function test_the_backfill_keeps_the_oldest_and_leaves_duplicates_working(): void
    {
        $migration = require database_path('migrations/2026_11_10_200001_add_signup_identity_to_users_table.php');
        $migration->down();

        $row = ['name' => 'X', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()];
        $first = DB::table('users')->insertGetId($row + ['email' => 'alibakar@gmail.com']);
        $second = DB::table('users')->insertGetId($row + ['email' => 'ali.bakar@gmail.com']);
        $other = DB::table('users')->insertGetId($row + ['email' => 'siti@mail.acme.com.my']);

        $migration->up();

        $this->assertSame('alibakar@gmail.com', DB::table('users')->where('id', $first)->value('email_canonical'));
        $this->assertNull(DB::table('users')->where('id', $second)->value('email_canonical'));
        $this->assertSame('siti@mail.acme.com.my', DB::table('users')->where('id', $other)->value('email_canonical'));
        $this->assertSame('acme.com.my', DB::table('users')->where('id', $other)->value('email_domain'));
    }
}
