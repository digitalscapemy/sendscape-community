<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The lost-phone escape hatch.
 *
 * Without it, an operator who loses both their device and their recovery codes
 * has no way back but a hand-written database edit. Mirrors user:promote: CLI
 * only, forceFill, and loud in the log.
 */
class DisableTwoFactor extends Command
{
    protected $signature = 'user:two-factor:disable {email}';

    protected $description = 'Turn off two-factor authentication for an account (recovery only)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error("No account with the address {$this->argument('email')}.");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactor()) {
            $this->info('Two-factor authentication is already off for that account.');

            return self::SUCCESS;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_timestep' => null,
        ])->save();

        // actor null => actor_type 'system': nobody was signed in, this came
        // from the command line.
        app(SecurityLog::class)->record('security.two_factor_disabled', $user, ['via' => 'cli']);

        Log::warning('two-factor disabled from the CLI', ['user_id' => $user->id]);

        $this->warn("Two-factor authentication disabled for {$user->email}.");

        return self::SUCCESS;
    }
}
