<?php

namespace Database\Seeders;

use App\Models\Domain;
use App\Models\QuotaCounter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Fictional demo account for marketing screenshots ONLY. Run it against a
 * throwaway database, never production:
 *   DB_DATABASE=database/launch-demo.sqlite php artisan migrate:fresh --seeder=LaunchDemoSeeder
 * Brand "Lumora" and every address here are made up.
 */
class LaunchDemoSeeder extends Seeder
{
    public function run(): void
    {
        mt_srand(42);

        $user = User::factory()->create([
            'name' => 'Ava Mitchell',
            'email' => 'ava@lumora.app',
            'password' => 'launch-demo-2026',
        ]);
        $user->forceFill([
            'email_verified_at' => now()->subMonths(4),
            'plan' => 'growth',
            'daily_limit' => 50000,
            'monthly_limit' => 500000,
            'created_at' => now()->subMonths(4),
            'country' => 'US',
            'timezone' => 'America/New_York',
            'quota_timezone' => 'America/New_York',
        ])->save();

        $domains = [];
        foreach (['lumora.app', 'mail.lumora.app', 'updates.lumora.app'] as $name) {
            $domains[] = Domain::create([
                'user_id' => $user->id,
                'domain' => $name,
                'verification_status' => 'verified',
                'dkim_status' => 'verified',
                'mail_from_status' => 'success',
                'mail_from_domain' => 'bounce.'.$name,
                'sending_enabled' => true,
                'verified_at' => now()->subMonths(3),
                'ses_tenant_at' => now()->subMonths(3),
                'last_checked_at' => now()->subHour(),
                'region' => 'us-east-1',
            ]);
        }

        $subjects = [
            'Your Lumora receipt #%d', 'Confirm your email address', 'Reset your password',
            'Your weekly workspace digest', 'New sign-in from Chrome on macOS', 'Invoice %d is ready',
            'Welcome to Lumora Pro', 'Your export is ready to download', 'Someone mentioned you in a comment',
            'Your trial ends in 3 days',
        ];
        $names = ['olivia', 'liam', 'noah', 'emma', 'sophia', 'jack', 'mia', 'lucas', 'amelia', 'ethan',
            'harper', 'leo', 'chloe', 'daniel', 'grace', 'henry', 'zoe', 'samuel', 'nora', 'owen'];
        $hosts = ['gmail.com', 'outlook.com', 'icloud.com', 'yahoo.com', 'proton.me', 'fastmail.com', 'hey.com'];

        $today = CarbonImmutable::now()->startOfDay();
        $rows = [];
        $todayCount = 0;
        $monthCount = 0;
        for ($d = 59; $d >= 0; $d--) {
            $day = $today->subDays($d);
            // Gentle growth with a weekday rhythm.
            $base = 1400 + (59 - $d) * 30;
            $weekend = in_array($day->dayOfWeekIso, [6, 7], true) ? 0.62 : 1.0;
            $n = (int) round($base * $weekend * (0.9 + mt_rand(0, 20) / 100));
            for ($i = 0; $i < $n; $i++) {
                $r = mt_rand(1, 10000);
                $status = $r <= 42 ? 'bounced' : ($r <= 44 ? 'complained' : ($r <= 110 ? 'accepted' : ($r <= 130 ? 'delayed' : 'delivered')));
                $at = $day->addSeconds(mt_rand(6 * 3600, 23 * 3600));
                if ($d === 0 && $at->isFuture()) {
                    $at = CarbonImmutable::now()->subMinutes(mt_rand(1, 300));
                }
                $domain = $domains[mt_rand(0, 9) < 6 ? 0 : (mt_rand(0, 1) ? 1 : 2)];
                $rows[] = [
                    'user_id' => $user->id,
                    'domain_id' => $domain->id,
                    'ses_message_id' => bin2hex(random_bytes(12)),
                    'from_address' => ['hello', 'billing', 'notifications', 'team'][mt_rand(0, 3)].'@'.$domain->domain,
                    'to_address' => $names[mt_rand(0, 19)].'.'.mt_rand(10, 99).'@'.$hosts[mt_rand(0, 6)],
                    'subject' => sprintf($subjects[mt_rand(0, 9)], mt_rand(10400, 19999)),
                    'channel' => mt_rand(0, 4) ? 'api' : 'smtp',
                    'status' => $status,
                    'bounce_type' => $status === 'bounced' ? 'Permanent' : null,
                    'created_at' => $at->toDateTimeString(),
                    'updated_at' => $at->toDateTimeString(),
                ];
                if ($d === 0) {
                    $todayCount++;
                }
                if ($at->isSameMonth($today)) {
                    $monthCount++;
                }
                if (count($rows) >= 500) {
                    DB::table('send_logs')->insert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows) {
            DB::table('send_logs')->insert($rows);
        }

        foreach ([['day', QuotaCounter::dayKey(null, $user), $todayCount], ['month', QuotaCounter::monthKey($user), $monthCount]] as [$p, $k, $c]) {
            QuotaCounter::create(['user_id' => $user->id, 'period' => $p, 'period_key' => $k, 'count' => $c]);
        }
    }
}
