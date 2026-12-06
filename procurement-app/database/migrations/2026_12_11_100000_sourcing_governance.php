<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0041 Phase 1: sourcing governance.
 *
 * - workspaces.late_policy: what a quotation after the deadline gets —
 *   strict (refused), record_late (kept, not eligible) or exception (kept
 *   and eligible with a recorded reason). Default record_late keeps today's
 *   behaviour (late offers were recorded and flagged).
 * - sourcing_events.policy_snapshot / late_policy: the policy in force when
 *   the event was issued; later setting changes never alter a running
 *   competition.
 * - sourcing_events.bids_opened_at / bids_opened_by: a sealed event's prices
 *   are read only after an authorized, recorded opening.
 * - quotations.eligible / late_reason / late_accepted_by.
 *
 * Additive: existing events keep their behaviour (no snapshot = today's
 * settings; sealed events already past closing count as opened, so nothing
 * already visible becomes hidden).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('late_policy', 12)->default('record_late');
        });
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->json('policy_snapshot')->nullable();
            $table->string('late_policy', 12)->nullable();
            $table->timestampTz('bids_opened_at')->nullable();
            $table->foreignUuid('bids_opened_by')->nullable()->constrained('users');
        });
        Schema::table('quotations', function (Blueprint $table) {
            $table->boolean('eligible')->default(true);
            $table->text('late_reason')->nullable();
            $table->foreignUuid('late_accepted_by')->nullable()->constrained('users');
        });

        // Sealed events already closed before this release had their prices shown at closing.
        DB::table('sourcing_events')->where('sealed', true)->whereNotNull('closed_at')->update(['bids_opened_at' => DB::raw('closed_at')]);

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE workspaces ADD CONSTRAINT workspaces_late_policy_check CHECK (late_policy IN ('strict', 'record_late', 'exception'));
                ALTER TABLE sourcing_events ADD CONSTRAINT sourcing_events_late_policy_check CHECK (late_policy IS NULL OR late_policy IN ('strict', 'record_late', 'exception'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE workspaces DROP CONSTRAINT IF EXISTS workspaces_late_policy_check; ALTER TABLE sourcing_events DROP CONSTRAINT IF EXISTS sourcing_events_late_policy_check;');
        }
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('late_accepted_by');
            $table->dropColumn(['eligible', 'late_reason']);
        });
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bids_opened_by');
            $table->dropColumn(['policy_snapshot', 'late_policy', 'bids_opened_at']);
        });
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('late_policy');
        });
    }
};
