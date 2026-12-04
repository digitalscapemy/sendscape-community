<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automations: an event-triggered graph of steps run once per contact.
 *
 * The graph lives in automation_versions, never on the automation row: every
 * save writes a new version and a run is pinned to the version it enrolled
 * on, so editing a live automation can never strand a contact half-way down
 * a step that no longer exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // Flat {key: string|number|boolean|date}; null = no validation.
            $table->json('schema')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('contact_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('name', 120);
            $table->json('payload')->nullable();
            // api | dashboard | system | mcp
            $table->string('source', 20)->default('api');
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['user_id', 'occurred_at']);
            $table->index(['user_id', 'name']);
        });

        Schema::create('automations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // enabled | disabled (string, not a DB enum - portable).
            $table->string('status')->default('disabled');
            // Copied from the current version's trigger step so event
            // ingestion is one indexed lookup, not a JSON scan.
            $table->string('trigger_event', 120)->nullable();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->unsignedInteger('runs_total')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'status', 'trigger_event']);
        });

        Schema::create('automation_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->json('graph');
            $table->timestamps();
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('automation_versions')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_event_id')->nullable()->constrained('contact_events')->nullOnDelete();
            // running | waiting | completed | failed | cancelled
            $table->string('status')->default('running');
            // The step to execute next (running) or the one parked on (waiting).
            $table->string('current_step_key', 64)->nullable();
            $table->timestamp('wake_at')->nullable();
            $table->string('waiting_for', 120)->nullable();
            // {event: {...}, wait_events: {name: {...}}}
            $table->json('context')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['automation_id', 'created_at']);
            $table->index(['status', 'wake_at']);
            $table->index(['user_id', 'status', 'waiting_for']);
        });

        Schema::create('automation_run_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('automation_runs')->cascadeOnDelete();
            $table->string('step_key', 64);
            $table->string('type', 40);
            // running | waiting | completed | failed | skipped
            $table->string('status');
            $table->json('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['run_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_run_steps');
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_versions');
        Schema::dropIfExists('automations');
        Schema::dropIfExists('contact_events');
        Schema::dropIfExists('event_definitions');
    }
};
