<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0040 O1, additive: the organization lives in the Asset app.
 *
 * - log_branches: the organization's branches; exactly one is the main
 *   branch (pgsql partial unique index). Ids copied from Central's on
 *   import, so records already pointing at them keep working.
 * - log_departments: organizational units, across branches (an optional
 *   home branch), same ids as Central's when imported.
 * - log_locations: one place model; offices and stores are places of a
 *   kind, in a branch, with codes, office type, building, floor, room, a
 *   responsible person and a status.
 * - log_people: staff fields (branch, office, job title, photo, dates,
 *   wider statuses).
 * - log_member_scopes: where a member reaches (organization, branches,
 *   offices), set in the app.
 * - log_resources.branch_id: the asset's accountable branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_branches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 160);
            $table->string('code', 20);
            $table->boolean('is_main')->default(false);
            $table->uuid('manager_id')->nullable();
            $table->string('country', 80)->nullable();
            $table->string('region', 120)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 190)->nullable();
            $table->date('opened_on')->nullable();
            $table->text('description')->nullable();
            // active, inactive, closed.
            $table->string('status', 10)->default('active');
            $table->timestamps();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('log_departments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 160);
            $table->string('code', 20);
            $table->uuid('branch_id')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->text('description')->nullable();
            $table->string('status', 10)->default('active');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'branch_id', 'log_branches');
            $table->unique(['organization_id', 'code']);
        });

        Schema::table('log_locations', function (Blueprint $table) {
            // site, building, office, store, room, other.
            $table->string('kind', 10)->default('other');
            $table->uuid('branch_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->string('code', 20)->nullable();
            $table->string('office_type', 24)->nullable();
            $table->string('building', 120)->nullable();
            $table->string('floor', 40)->nullable();
            $table->string('room', 40)->nullable();
            $table->uuid('responsible_person_id')->nullable();
            $table->text('description')->nullable();
            TenantSchema::foreign($table, 'branch_id', 'log_branches');
            TenantSchema::foreign($table, 'responsible_person_id', 'log_people');
            $table->index(['organization_id', 'branch_id', 'kind']);
        });

        Schema::table('log_people', function (Blueprint $table) {
            $table->uuid('branch_id')->nullable();
            $table->uuid('office_id')->nullable();
            $table->string('job_title', 120)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            TenantSchema::foreign($table, 'branch_id', 'log_branches');
            TenantSchema::foreign($table, 'office_id', 'log_locations');
            $table->index(['organization_id', 'branch_id']);
            $table->index(['organization_id', 'office_id']);
        });

        Schema::create('log_member_scopes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('user_id');
            // organization (whole), branch, office.
            $table->string('scope_type', 12);
            $table->uuid('scope_id')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'user_id', 'scope_type', 'scope_id'], 'log_member_scopes_once');
            $table->index(['organization_id', 'user_id']);
        });

        Schema::table('log_resources', function (Blueprint $table) {
            $table->uuid('branch_id')->nullable();
            $table->string('asset_tag', 60)->nullable();
            TenantSchema::foreign($table, 'branch_id', 'log_branches');
            $table->index(['organization_id', 'branch_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX log_branches_one_main ON log_branches (organization_id) WHERE is_main;
                ALTER TABLE log_branches ADD CONSTRAINT log_branches_status_check CHECK (status IN ('active', 'inactive', 'closed'));
                ALTER TABLE log_departments ADD CONSTRAINT log_departments_status_check CHECK (status IN ('active', 'archived'));
                ALTER TABLE log_locations ADD CONSTRAINT log_locations_kind_check CHECK (kind IN ('site', 'building', 'office', 'store', 'room', 'other'));
                ALTER TABLE log_member_scopes ADD CONSTRAINT log_member_scopes_type_check
                    CHECK ((scope_type = 'organization' AND scope_id IS NULL) OR (scope_type IN ('branch', 'office') AND scope_id IS NOT NULL));
                ALTER TABLE log_people DROP CONSTRAINT IF EXISTS log_people_status_check;
                ALTER TABLE log_people ADD CONSTRAINT log_people_status_check
                    CHECK (employment_status IN ('active', 'inactive', 'on_leave', 'suspended', 'resigned', 'terminated', 'retired', 'left'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_people DROP CONSTRAINT IF EXISTS log_people_status_check;
                UPDATE log_people SET employment_status = 'left' WHERE employment_status IN ('resigned', 'terminated', 'retired');
                UPDATE log_people SET employment_status = 'suspended' WHERE employment_status = 'inactive';
                ALTER TABLE log_people ADD CONSTRAINT log_people_status_check CHECK (employment_status IN ('active', 'on_leave', 'suspended', 'left'));
                SQL);
        }
        Schema::table('log_resources', function (Blueprint $table) {
            $table->dropForeign('log_resources_branch_id_tenant_fk');
            $table->dropIndex(['organization_id', 'branch_id']);
            $table->dropColumn(['branch_id', 'asset_tag']);
        });
        Schema::dropIfExists('log_member_scopes');
        Schema::table('log_people', function (Blueprint $table) {
            $table->dropForeign('log_people_branch_id_tenant_fk');
            $table->dropForeign('log_people_office_id_tenant_fk');
            $table->dropIndex(['organization_id', 'branch_id']);
            $table->dropIndex(['organization_id', 'office_id']);
            $table->dropColumn(['branch_id', 'office_id', 'job_title', 'photo_path', 'started_on', 'ended_on']);
        });
        Schema::table('log_locations', function (Blueprint $table) {
            $table->dropForeign('log_locations_branch_id_tenant_fk');
            $table->dropForeign('log_locations_responsible_person_id_tenant_fk');
            $table->dropIndex(['organization_id', 'branch_id', 'kind']);
            $table->dropColumn(['kind', 'branch_id', 'department_id', 'code', 'office_type', 'building', 'floor', 'room', 'responsible_person_id', 'description']);
        });
        Schema::dropIfExists('log_departments');
        Schema::dropIfExists('log_branches');
    }
};
