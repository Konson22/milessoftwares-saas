<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0041 D10 (Phase 2): procurement policy profiles and sealing mode.
 *
 * - procurement_policy_profiles: a named set of rules that differ from the
 *   organization's (a donor's or a fund's): minimum quotations, method
 *   limits, deadline policy, committees, declarations, sealing. Matched to a
 *   requisition by its funding reference, or chosen on the event.
 * - sourcing_events.policy_profile_id: the profile an event follows; its
 *   rules are copied into the policy snapshot at issue (D2).
 * - workspaces.sealed_methods: methods sealed besides RFP and tender
 *   (always sealed). Default none: today's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_policy_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 120);
            $table->string('name_key', 120);
            $table->text('description')->nullable();
            // Matched against requisition (and line) funding references, case ignored.
            $table->string('funding_match', 120)->nullable();
            $table->json('overrides');
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'name_key']);
        });

        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->uuid('policy_profile_id')->nullable();
            TenantSchema::foreign($table, 'policy_profile_id', 'procurement_policy_profiles');
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->json('sealed_methods')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE procurement_policy_profiles ADD CONSTRAINT procurement_policy_profiles_match_check CHECK (funding_match IS NULL OR length(trim(funding_match)) > 0)');
        }
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('sealed_methods');
        });
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->dropForeign('sourcing_events_policy_profile_id_tenant_fk');
            $table->dropColumn('policy_profile_id');
        });
        Schema::dropIfExists('procurement_policy_profiles');
    }
};
