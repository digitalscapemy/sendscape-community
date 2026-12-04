<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Multi-user access WITHOUT re-tenanting the database.
     *
     * users.id stays the account key and always will: SES tenants are named
     * user-{id} and already exist in production AWS, payments.user_id anchors
     * tax-retention records, and QuotaCounter::reserve() locks the user row to
     * debit the credits wallet. An accounts table would mean either renaming
     * live SES tenants - a reputation reset, the exact thing tenants exist to
     * prevent - or keeping a users-shaped id anyway.
     *
     * So a team is a set of people allowed to act as an EXISTING tenant, not a
     * new tenant. $request->user() stays the human; $request->account() is the
     * User row that owns the data.
     */
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();

            // The User row that IS the account. Never repointed.
            $table->foreignId('account_user_id')->constrained('users')->cascadeOnDelete();

            // The person.
            $table->foreignId('member_user_id')->constrained('users')->cascadeOnDelete();

            // App\Support\Roles. A string, not an enum column: SQLite locally,
            // Postgres in prod, and the role set will grow.
            $table->string('role', 20);

            // active|suspended. Only 'active' is written today, but the
            // resolver already filters on it, so suspend-without-removing is a
            // later one-liner rather than a migration.
            $table->string('status', 20)->default('active');

            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            // One seat per person per account - and the exact lookup the
            // account resolver runs on every single dashboard request.
            $table->unique(['account_user_id', 'member_user_id']);
            // "Which accounts may I act as?" - the switcher.
            $table->index(['member_user_id', 'status']);
        });

        // Owner rows for every existing account, so memberships is the COMPLETE
        // member list from day one and the resolver has a single code path.
        // Tombstones are skipped: nothing may authenticate as one.
        $now = now();

        User::query()
            ->whereNull('purged_at')
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($now) {
                DB::table('memberships')->insertOrIgnore(
                    $users->map(fn (User $u) => [
                        'account_user_id' => $u->id,
                        'member_user_id' => $u->id,
                        'role' => 'owner',
                        'status' => 'active',
                        'accepted_at' => $u->created_at ?? $now,
                        'created_at' => $u->created_at ?? $now,
                        'updated_at' => $now,
                    ])->all()
                );
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
