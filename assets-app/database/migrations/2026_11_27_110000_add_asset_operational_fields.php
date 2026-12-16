<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0033 phase 1, assets: the department (Central's) that owns an asset,
 * when it was acquired, and its operational status. The status is the one
 * stored override of availability (ADR-0033 §2.6): available, restricted,
 * under maintenance, out of service or inactive, changed only through an
 * audited transition. Photos and documents are work files on the asset.
 * Additive: existing assets are available.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_resources', function (Blueprint $table) {
            $table->uuid('department_id')->nullable();
            $table->date('acquired_on')->nullable();
            $table->string('operational_status', 24)->default('available');
            $table->string('operational_note', 500)->nullable();
            $table->timestampTz('operational_changed_at')->nullable();
            $table->index(['organization_id', 'operational_status']);
            $table->index(['organization_id', 'department_id']);
        });

        Schema::table('log_work_files', function (Blueprint $table) {
            $table->uuid('resource_id')->nullable();
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            $table->index(['organization_id', 'resource_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_operational_status_check
                    CHECK (operational_status IN ('available', 'restricted', 'under_maintenance', 'out_of_service', 'inactive'));
                ALTER TABLE log_work_files DROP CONSTRAINT log_work_files_owner_check;
                ALTER TABLE log_work_files ADD CONSTRAINT log_work_files_owner_check CHECK (num_nonnulls(task_id, exception_id, resource_id) = 1);
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_operational_status_check;
                ALTER TABLE log_work_files DROP CONSTRAINT log_work_files_owner_check;
                DELETE FROM log_work_files WHERE resource_id IS NOT NULL;
                ALTER TABLE log_work_files ADD CONSTRAINT log_work_files_owner_check CHECK ((task_id IS NULL) <> (exception_id IS NULL));
                SQL);
        }
        Schema::table('log_work_files', function (Blueprint $table) {
            $table->dropForeign($table->getTable().'_resource_id_tenant_fk');
            $table->dropIndex(['organization_id', 'resource_id']);
            $table->dropColumn('resource_id');
        });
        Schema::table('log_resources', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'operational_status']);
            $table->dropIndex(['organization_id', 'department_id']);
            $table->dropColumn(['department_id', 'acquired_on', 'operational_status', 'operational_note', 'operational_changed_at']);
        });
    }
};
