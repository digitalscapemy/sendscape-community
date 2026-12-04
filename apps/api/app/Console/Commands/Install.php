<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * First-run setup for a self-hosted instance: creates the operator account
 * (superadmin, email already verified, owner of its own workspace).
 *
 * Interactive by default; `--email`, `--name` and `--password` (or
 * SENDSCAPE_ADMIN_PASSWORD) make it scriptable for docker-compose. Does
 * nothing if a superadmin already exists, so it is safe to run on every boot.
 */
class Install extends Command
{
    protected $signature = 'sendscape:install
        {--email= : Operator email address}
        {--name= : Operator display name}
        {--password= : Operator password (or SENDSCAPE_ADMIN_PASSWORD)}
        {--force : Create another superadmin even if one exists}';

    protected $description = 'Create the first operator (superadmin) account on a new instance';

    public function handle(): int
    {
        if (! $this->option('force') && User::where('is_superadmin', true)->exists()) {
            $this->info('An operator account already exists - nothing to do.');

            return self::SUCCESS;
        }

        $interactive = $this->input->isInteractive();

        $email = $this->option('email') ?: ($interactive ? $this->ask('Operator email') : null);
        $name = $this->option('name') ?: ($interactive ? $this->ask('Name', 'Admin') : 'Admin');
        $password = $this->option('password') ?: env('SENDSCAPE_ADMIN_PASSWORD')
            ?: ($interactive ? $this->secret('Password (at least 12 characters)') : null);

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password],
            [
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'min:12'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::create(['name' => $name, 'email' => $email, 'password' => $password]);

        // Not mass-assignable on purpose (see user:promote): forceFill only.
        $user->forceFill([
            'is_superadmin' => true,
            'email_verified_at' => now(),
        ])->save();

        Membership::createOwner($user);

        $this->info("Operator account created for {$user->email}.");
        $this->line('Sign in at '.rtrim((string) config('app.frontend_url'), '/').'/login and open Superadmin to finish setup.');

        return self::SUCCESS;
    }
}
