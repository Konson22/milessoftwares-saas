<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0041 D6 (Phase 2): evaluation committees and conflict-of-interest
 * declarations.
 *
 * - procurement_committees / procurement_committee_members: named sets of
 *   people with a role each (chair, member, technical, financial,
 *   secretary, observer). Only chair, member, technical and financial score.
 * - sourcing_events.committee_id + committee_snapshot: the committee an
 *   event uses, its members copied when the event is issued (D2), so later
 *   changes to the committee never change who evaluates a running event.
 * - conflict_declarations: one per person and event. "No conflict" may later
 *   become "conflict"; a declared conflict is never withdrawn.
 * - workspaces.committee_methods / require_conflict_declaration: the policy.
 *   Defaults keep today's behaviour (no committee, no declaration needed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_committees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 120);
            $table->string('name_key', 120);
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'name_key']);
        });

        Schema::create('procurement_committee_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('committee_id');
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('user_name');
            $table->string('role', 12)->default('member');
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'committee_id', 'procurement_committees');
            $table->unique(['organization_id', 'committee_id', 'user_id']);
        });

        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->uuid('committee_id')->nullable();
            $table->json('committee_snapshot')->nullable();
            TenantSchema::foreign($table, 'committee_id', 'procurement_committees');
        });

        Schema::create('conflict_declarations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('sourcing_event_id');
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('user_name');
            $table->boolean('has_conflict');
            $table->text('details')->nullable();
            $table->timestampTz('declared_at');
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'sourcing_event_id', 'sourcing_events');
            $table->unique(['organization_id', 'sourcing_event_id', 'user_id']);
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->json('committee_methods')->nullable();
            $table->boolean('require_conflict_declaration')->default(false);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE procurement_committee_members ADD CONSTRAINT procurement_committee_members_role_check CHECK (role IN ('chair', 'member', 'technical', 'financial', 'secretary', 'observer'));
                ALTER TABLE conflict_declarations ADD CONSTRAINT conflict_declarations_details_check CHECK (NOT has_conflict OR (details IS NOT NULL AND length(trim(details)) > 0));
                SQL);
        }
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['committee_methods', 'require_conflict_declaration']);
        });
        Schema::dropIfExists('conflict_declarations');
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->dropForeign('sourcing_events_committee_id_tenant_fk');
            $table->dropColumn(['committee_id', 'committee_snapshot']);
        });
        Schema::dropIfExists('procurement_committee_members');
        Schema::dropIfExists('procurement_committees');
    }
};
