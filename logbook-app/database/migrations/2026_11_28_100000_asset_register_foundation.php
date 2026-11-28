<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0034 phase 1, the asset foundation. All additive:
 *
 * - Registration: barcode, ownership and acquisition (cost in its own
 *   currency, supplier, reference, warranty, useful life), commissioning
 *   and physical condition.
 * - Lifecycle stage, apart from availability (operational_status). The
 *   older `status` (active/inactive/retired) stays and follows the stage,
 *   so every existing query keeps working; existing assets get the stage
 *   their status means.
 * - Vehicle details: one row per vehicle for what the system checks
 *   (registration number unique per workspace, fuel type, odometer at
 *   registration). Descriptive specifications stay template fields.
 * - Custody: an assignment is an operator (a user, as before) or the
 *   custodian (a user, a person without a login, a department or a
 *   location). Existing assignments are operators.
 * - Log sheets remember the starter they came from, so applying an
 *   asset type's package twice links the sheet instead of copying it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_resources', function (Blueprint $table) {
            $table->string('barcode', 64)->nullable();
            $table->string('ownership_type', 16)->nullable();
            $table->decimal('purchase_cost', 14, 2)->nullable();
            $table->char('purchase_currency', 3)->nullable();
            $table->string('supplier', 160)->nullable();
            $table->string('purchase_reference', 80)->nullable();
            $table->date('warranty_expires_on')->nullable();
            $table->unsignedSmallInteger('useful_life_months')->nullable();
            $table->date('commissioned_on')->nullable();
            $table->string('condition', 12)->nullable();
            $table->string('lifecycle_stage', 24)->default('active');
            $table->unique(['organization_id', 'barcode']);
            $table->index(['organization_id', 'lifecycle_stage']);
        });
        DB::table('log_resources')->where('status', 'retired')->update(['lifecycle_stage' => 'retired']);
        DB::table('log_resources')->where('status', 'inactive')->update(['lifecycle_stage' => 'temporarily_inactive']);

        Schema::create('log_vehicle_details', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('log_resource_id');
            $table->string('registration_number', 24)->nullable();
            $table->string('vin', 32)->nullable();
            $table->string('engine_number', 40)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('fuel_type', 12)->nullable();
            $table->decimal('tank_capacity_l', 8, 1)->nullable();
            $table->string('transmission', 12)->nullable();
            $table->unsignedInteger('odometer_at_registration')->nullable();
            $table->string('licence_class', 16)->nullable();
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            $table->unique(['organization_id', 'log_resource_id']);
            $table->unique(['organization_id', 'registration_number']);
            $table->unique(['organization_id', 'vin']);
        });

        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
            $table->string('role', 12)->default('operator');
            $table->uuid('person_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->uuid('location_id')->nullable();
            $table->string('condition', 12)->nullable();
            TenantSchema::foreign($table, 'person_id', 'log_people');
            TenantSchema::foreign($table, 'location_id', 'log_locations');
            $table->index(['organization_id', 'log_resource_id', 'role']);
            $table->index(['organization_id', 'department_id']);
            $table->index(['organization_id', 'location_id']);
        });

        Schema::table('log_sheets', function (Blueprint $table) {
            $table->string('starter_key', 48)->nullable();
            $table->index(['organization_id', 'logbook_id', 'starter_key']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_lifecycle_check CHECK (lifecycle_stage IN
                    ('registered', 'received', 'commissioned', 'active', 'temporarily_inactive', 'decommissioned', 'disposed', 'retired'));
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_ownership_check
                    CHECK (ownership_type IS NULL OR ownership_type IN ('owned', 'leased', 'rented', 'donated', 'borrowed'));
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_condition_check
                    CHECK (condition IS NULL OR condition IN ('new', 'good', 'fair', 'poor', 'unusable'));
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_cost_check CHECK (purchase_cost IS NULL OR purchase_cost >= 0);
                ALTER TABLE log_vehicle_details ADD CONSTRAINT log_vehicle_details_fuel_check
                    CHECK (fuel_type IS NULL OR fuel_type IN ('diesel', 'petrol', 'electric', 'hybrid', 'other'));
                ALTER TABLE log_resource_assignments ADD CONSTRAINT log_resource_assignments_role_check CHECK (role IN ('custodian', 'operator'));
                ALTER TABLE log_resource_assignments ADD CONSTRAINT log_resource_assignments_target_check
                    CHECK (num_nonnulls(user_id, person_id, department_id, location_id) = 1);
                ALTER TABLE log_resource_assignments ADD CONSTRAINT log_resource_assignments_operator_check
                    CHECK (role = 'custodian' OR user_id IS NOT NULL);
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_lifecycle_check;
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_ownership_check;
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_condition_check;
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_cost_check;
                ALTER TABLE log_resource_assignments DROP CONSTRAINT log_resource_assignments_role_check;
                ALTER TABLE log_resource_assignments DROP CONSTRAINT log_resource_assignments_target_check;
                ALTER TABLE log_resource_assignments DROP CONSTRAINT log_resource_assignments_operator_check;
                SQL);
        }
        // Custodians that are not users cannot go back into a users-only table.
        DB::table('log_resource_assignments')->whereNull('user_id')->delete();
        Schema::table('log_sheets', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'logbook_id', 'starter_key']);
            $table->dropColumn('starter_key');
        });
        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->dropForeign($table->getTable().'_person_id_tenant_fk');
            $table->dropForeign($table->getTable().'_location_id_tenant_fk');
            $table->dropIndex(['organization_id', 'log_resource_id', 'role']);
            $table->dropIndex(['organization_id', 'department_id']);
            $table->dropIndex(['organization_id', 'location_id']);
            $table->dropColumn(['role', 'person_id', 'department_id', 'location_id', 'condition']);
        });
        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->uuid('user_id')->nullable(false)->change();
        });
        Schema::dropIfExists('log_vehicle_details');
        Schema::table('log_resources', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'barcode']);
            $table->dropIndex(['organization_id', 'lifecycle_stage']);
            $table->dropColumn([
                'barcode', 'ownership_type', 'purchase_cost', 'purchase_currency', 'supplier', 'purchase_reference',
                'warranty_expires_on', 'useful_life_months', 'commissioned_on', 'condition', 'lifecycle_stage',
            ]);
        });
    }
};
