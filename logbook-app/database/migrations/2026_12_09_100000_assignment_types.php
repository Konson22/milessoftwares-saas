<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0040 O3 (brief §12–§13, §15): assignment types on the one custody
 * engine.
 *
 * - log_resource_assignments.assignment_type (custodian rows): staff (a
 *   member or a person), office (an office or room, shared use),
 *   store (in store: unallocated), location (a site or other place),
 *   department (legacy shared custody).
 *   Backfilled from the target.
 * - accountable_person_id: for office custody (required) and store custody, the staff member
 *   who answers for it. It is not personal allocation: allocation limits
 *   count only custody held by the person themself.
 * - log_asset_handovers.accountable_person_id: who acknowledges an office
 *   handover.
 * - At most one open custody per asset, in the database as well as in the
 *   engine's lock (brief §13: no conflicting active assignments).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->string('assignment_type', 12)->nullable();
            $table->uuid('accountable_person_id')->nullable();
            TenantSchema::foreign($table, 'accountable_person_id', 'log_people');
            $table->index(['organization_id', 'assignment_type']);
        });
        Schema::table('log_asset_handovers', function (Blueprint $table) {
            $table->uuid('accountable_person_id')->nullable();
            TenantSchema::foreign($table, 'accountable_person_id', 'log_people');
        });

        DB::table('log_resource_assignments')->where('role', 'custodian')->where(fn ($q) => $q->whereNotNull('user_id')->orWhereNotNull('person_id'))
            ->update(['assignment_type' => 'staff']);
        DB::table('log_resource_assignments')->where('role', 'custodian')->whereNotNull('department_id')->update(['assignment_type' => 'department']);
        DB::table('log_resource_assignments')->where('role', 'custodian')->whereNull('assignment_type')->whereNotNull('location_id')
            ->whereIn('location_id', DB::table('log_locations')->where('kind', 'store')->select('id'))->update(['assignment_type' => 'store']);
        DB::table('log_resource_assignments')->where('role', 'custodian')->whereNull('assignment_type')->whereNotNull('location_id')
            ->whereIn('location_id', DB::table('log_locations')->whereIn('kind', ['office', 'room'])->select('id'))->update(['assignment_type' => 'office']);
        DB::table('log_resource_assignments')->where('role', 'custodian')->whereNull('assignment_type')->whereNotNull('location_id')
            ->update(['assignment_type' => 'location']);

        DB::statement("CREATE UNIQUE INDEX log_resource_assignments_one_open_custody ON log_resource_assignments (organization_id, log_resource_id) WHERE role = 'custodian' AND ends_on IS NULL");
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_resource_assignments ADD CONSTRAINT log_resource_assignments_type_check
                    CHECK (assignment_type IS NULL OR assignment_type IN ('staff', 'office', 'store', 'location', 'department'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE log_resource_assignments DROP CONSTRAINT IF EXISTS log_resource_assignments_type_check');
        }
        DB::statement('DROP INDEX IF EXISTS log_resource_assignments_one_open_custody');
        Schema::table('log_asset_handovers', function (Blueprint $table) {
            $table->dropForeign('log_asset_handovers_accountable_person_id_tenant_fk');
            $table->dropColumn('accountable_person_id');
        });
        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->dropForeign('log_resource_assignments_accountable_person_id_tenant_fk');
            $table->dropIndex(['organization_id', 'assignment_type']);
            $table->dropColumn(['assignment_type', 'accountable_person_id']);
        });
    }
};
