<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 3 (A10, D3), additive. A session stays an event-mode
 * entry (ADR-0030: a start, then an end); what happens in between is
 * recorded beside it:
 *
 * - log_session_events: pause, resume, an intermediate reading, a note,
 *   and a handover to another member, who accepts or declines it. Rows
 *   are never changed except a handover's answer. client_id makes the
 *   phone's offline events idempotent.
 * - log_entries.held_by: who carries the session on after an accepted
 *   handover (null: its author). paused_seconds: the time paused, fixed
 *   at submission, so durations and duration-based fuel estimates leave
 *   pauses out.
 * - log_booking_policies.exclusive_use: one session at a time on the
 *   assets the policy covers (vehicles always are).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_session_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('log_entry_id');
            $table->string('client_id', 64)->nullable();
            $table->string('type', 12);
            $table->timestampTz('at');
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->string('note', 500)->nullable();
            // A reading: the number field read and its value, exact.
            $table->string('field', 64)->nullable();
            $table->string('value', 40)->nullable();
            // A handover: who it goes to, and their answer.
            $table->foreignUuid('to_user_id')->nullable()->constrained('users');
            $table->string('answer', 10)->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_entry_id', 'log_entries');
            $table->index(['organization_id', 'log_entry_id', 'at']);
            $table->index(['organization_id', 'to_user_id', 'answer']);
            $table->unique(['organization_id', 'log_entry_id', 'client_id']);
        });

        Schema::table('log_entries', function (Blueprint $table) {
            $table->foreignUuid('held_by')->nullable()->constrained('users');
            $table->unsignedInteger('paused_seconds')->default(0);
            $table->index(['organization_id', 'held_by']);
        });

        Schema::table('log_booking_policies', function (Blueprint $table) {
            $table->boolean('exclusive_use')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('log_booking_policies', fn (Blueprint $table) => $table->dropColumn('exclusive_use'));
        Schema::table('log_entries', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'held_by']);
            $table->dropConstrainedForeignId('held_by');
            $table->dropColumn('paused_seconds');
        });
        Schema::dropIfExists('log_session_events');
    }
};
