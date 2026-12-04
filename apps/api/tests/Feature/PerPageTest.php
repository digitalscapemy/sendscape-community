<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every paginated dashboard list takes the "Rows per page" choice
 * (Concerns\PerPage): one of 25/50/100 is honoured, anything else is a 422,
 * and leaving it out keeps the list's own default. Cloud-only lists are
 * covered by the package's CloudPerPageTest.
 */
class PerPageTest extends TestCase
{
    use RefreshDatabase;

    /** [path (with a {broadcast} placeholder), superadmin?, default per page] */
    public static function lists(): array
    {
        return [
            'send logs' => ['/api/send-logs', false, 50],
            'suppressions' => ['/api/suppressions', false, 50],
            'broadcasts' => ['/api/broadcasts', false, 20],
            'broadcast recipients' => ['/api/broadcasts/{broadcast}/recipients', false, 50],
            'contacts' => ['/api/contacts', false, 15],
            'security events' => ['/api/settings/security-events', false, 20],
            'superadmin users' => ['/api/superadmin/users', true, 25],
            'superadmin send logs' => ['/api/superadmin/send-logs', true, 50],
            'superadmin suppressions' => ['/api/superadmin/suppressions', true, 25],
            'superadmin bans' => ['/api/superadmin/bans', true, 25],
            'superadmin blocked domains' => ['/api/superadmin/blocked-domains', true, 25],
            'superadmin announcements' => ['/api/superadmin/announcements', true, 25],
        ];
    }

    private function path(string $template, User $user): string
    {
        if (str_contains($template, '{broadcast}')) {
            $broadcast = Broadcast::create([
                'user_id' => $user->id, 'status' => 'sent', 'from_address' => 'news@example.com',
                'subject' => 'Hi', 'audience_type' => 'all',
            ]);
            $template = str_replace('{broadcast}', (string) $broadcast->id, $template);
        }

        return $template;
    }

    #[DataProvider('lists')]
    public function test_per_page_is_honoured_and_bounded(string $template, bool $superadmin, int $default): void
    {
        $user = $superadmin ? User::factory()->superadmin()->create() : User::factory()->create();
        Sanctum::actingAs($user);
        $path = $this->path($template, $user);

        $this->getJson($path)->assertOk()->assertJsonPath('per_page', $default);
        $this->getJson("{$path}?per_page=100")->assertOk()->assertJsonPath('per_page', 100);
        $this->getJson("{$path}?per_page=7")->assertStatus(422);
        $this->getJson("{$path}?per_page=10000")->assertStatus(422);
    }
}
