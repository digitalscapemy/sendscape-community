<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * The only way to grant (or revoke) superadmin. The flag is deliberately not
 * mass-assignable, so no API or signup path can ever set it.
 */
class PromoteUser extends Command
{
    protected $signature = 'user:promote {email} {--demote : Revoke superadmin instead}';

    protected $description = 'Grant (or revoke with --demote) superadmin to a user by email';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error("No user found with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $grant = ! $this->option('demote');
        $user->forceFill(['is_superadmin' => $grant])->save();

        $this->info(($grant ? 'Promoted ' : 'Demoted ')."{$user->email} ".($grant ? 'to' : 'from').' superadmin.');

        return self::SUCCESS;
    }
}
