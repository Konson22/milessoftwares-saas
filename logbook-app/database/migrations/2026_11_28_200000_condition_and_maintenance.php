<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0034 phase 2, condition and maintenance. All additive:
 *
 * - Issues stay log_exceptions (decision 5). They gain a category, the
 *   impact on the asset, a safety restriction with its clearance, a
 *   deferral date and a duplicate link; the statuses gain awaiting_parts,
 *   deferred and duplicate. Existing rows keep their status and get
 *   restriction "none".
 * - One maintenance record (decision 6): request → approved → assigned
 *   (the work order) → in_progress → completed → verified, or rejected /
 *   cancelled. One record may cover several issues.
 * - Preventive plans: every so many days and/or so much usage (odometer
 *   km or hour-meter hours), first due wins; each due cycle opens one
 *   record, never two (plan_cycle is unique).
 * - Work files may belong to a maintenance record (evidence, documents).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_exceptions', function (Blueprint $table) {
            $table->string('category', 32)->nullable();
            // none, reduced, stopped: what the problem does to the asset.
            $table->string('impact', 16)->nullable();
            // none, restricted, out_of_service: the safety restriction while it is open.
            $table->string('restriction', 16)->default('none');
            $table->timestampTz('cleared_at')->nullable();
            $table->foreignUuid('cleared_by')->nullable()->constrained('users');
            $table->text('clearance_note')->nullable();
            $table->date('deferred_until')->nullable();
            $table->uuid('duplicate_of_id')->nullable();
            TenantSchema::foreign($table, 'duplicate_of_id', 'log_exceptions');
            $table->index(['organization_id', 'resource_id', 'status']);
        });

        Schema::create('log_maintenance_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('resource_id');
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->unsignedInteger('interval_days')->nullable();
            $table->decimal('interval_usage', 12, 1)->nullable();
            // odometer or hour_meter, with interval_usage.
            $table->string('usage_measure', 16)->nullable();
            $table->unsignedInteger('lead_days')->default(7);
            $table->decimal('lead_usage', 12, 1)->nullable();
            $table->date('last_done_on')->nullable();
            $table->decimal('last_done_reading', 12, 1)->nullable();
            $table->string('priority', 16)->default('normal');
            $table->boolean('take_out_of_service')->default(false);
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            $table->index(['organization_id', 'resource_id']);
        });

        Schema::create('log_maintenance', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->uuid('resource_id');
            $table->uuid('plan_id')->nullable();
            // "{plan}:{cycle}" for a preventive record: one per plan and due cycle.
            $table->string('plan_cycle', 80)->nullable();
            // corrective, preventive.
            $table->string('kind', 16)->default('corrective');
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->string('priority', 16)->default('normal');
            $table->string('status', 16)->default('requested');
            // Starting the work makes the asset "under maintenance" until it is verified.
            $table->boolean('take_out_of_service')->default(false);
            $table->foreignUuid('requested_by')->nullable()->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            // The work order: a member and/or an outside provider, by a date.
            $table->foreignUuid('assignee_id')->nullable()->constrained('users');
            $table->string('provider', 160)->nullable();
            $table->date('due_on')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users');
            $table->text('work_done')->nullable();
            $table->text('parts_used')->nullable();
            $table->decimal('labour_hours', 8, 2)->nullable();
            // What the work cost, in the currency it was paid in (no accounting here).
            $table->decimal('cost', 14, 2)->nullable();
            $table->char('cost_currency', 3)->nullable();
            $table->decimal('reading', 12, 1)->nullable();
            $table->string('reading_measure', 16)->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users');
            $table->text('verification_note')->nullable();
            $table->text('cancelled_reason')->nullable();
            // The availability the asset had before the work took it out of service.
            $table->string('availability_before', 24)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            TenantSchema::foreign($table, 'plan_id', 'log_maintenance_plans');
            $table->unique(['organization_id', 'reference']);
            $table->unique(['organization_id', 'plan_cycle']);
            $table->index(['organization_id', 'resource_id', 'status']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('log_maintenance_issues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('maintenance_id');
            $table->uuid('exception_id');
            $table->timestamp('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'maintenance_id', 'log_maintenance');
            TenantSchema::foreign($table, 'exception_id', 'log_exceptions');
            $table->unique(['organization_id', 'maintenance_id', 'exception_id']);
            $table->index(['organization_id', 'exception_id']);
        });

        Schema::table('log_work_files', function (Blueprint $table) {
            $table->uuid('maintenance_id')->nullable();
            TenantSchema::foreign($table, 'maintenance_id', 'log_maintenance');
            $table->index(['organization_id', 'maintenance_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_exceptions DROP CONSTRAINT log_exceptions_status_check;
                ALTER TABLE log_exceptions ADD CONSTRAINT log_exceptions_status_check
                    CHECK (status IN ('open', 'in_progress', 'awaiting_parts', 'deferred', 'resolved', 'closed', 'duplicate'));
                ALTER TABLE log_exceptions ADD CONSTRAINT log_exceptions_restriction_check CHECK (restriction IN ('none', 'restricted', 'out_of_service'));
                ALTER TABLE log_exceptions ADD CONSTRAINT log_exceptions_impact_check CHECK (impact IS NULL OR impact IN ('none', 'reduced', 'stopped'));
                ALTER TABLE log_maintenance ADD CONSTRAINT log_maintenance_status_check
                    CHECK (status IN ('requested', 'approved', 'assigned', 'in_progress', 'completed', 'verified', 'rejected', 'cancelled'));
                ALTER TABLE log_maintenance ADD CONSTRAINT log_maintenance_kind_check CHECK (kind IN ('corrective', 'preventive'));
                ALTER TABLE log_maintenance ADD CONSTRAINT log_maintenance_priority_check CHECK (priority IN ('low', 'normal', 'high', 'urgent'));
                ALTER TABLE log_maintenance ADD CONSTRAINT log_maintenance_cost_check CHECK (cost IS NULL OR (cost >= 0 AND cost_currency IS NOT NULL));
                ALTER TABLE log_maintenance_plans ADD CONSTRAINT log_maintenance_plans_interval_check
                    CHECK (interval_days IS NOT NULL OR (interval_usage IS NOT NULL AND usage_measure IN ('odometer', 'hour_meter')));
                ALTER TABLE log_maintenance_plans ADD CONSTRAINT log_maintenance_plans_priority_check CHECK (priority IN ('low', 'normal', 'high', 'urgent'));
                ALTER TABLE log_work_files DROP CONSTRAINT log_work_files_owner_check;
                ALTER TABLE log_work_files ADD CONSTRAINT log_work_files_owner_check CHECK (num_nonnulls(task_id, exception_id, resource_id, maintenance_id) = 1);
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_work_files DROP CONSTRAINT log_work_files_owner_check;
                DELETE FROM log_work_files WHERE maintenance_id IS NOT NULL;
                ALTER TABLE log_work_files ADD CONSTRAINT log_work_files_owner_check CHECK (num_nonnulls(task_id, exception_id, resource_id) = 1);
                ALTER TABLE log_exceptions DROP CONSTRAINT log_exceptions_status_check;
                ALTER TABLE log_exceptions DROP CONSTRAINT log_exceptions_restriction_check;
                ALTER TABLE log_exceptions DROP CONSTRAINT log_exceptions_impact_check;
                UPDATE log_exceptions SET status = 'open' WHERE status IN ('awaiting_parts', 'deferred');
                UPDATE log_exceptions SET status = 'closed' WHERE status = 'duplicate';
                ALTER TABLE log_exceptions ADD CONSTRAINT log_exceptions_status_check CHECK (status IN ('open', 'in_progress', 'resolved', 'closed'));
                SQL);
        }
        Schema::table('log_work_files', function (Blueprint $table) {
            $table->dropForeign($table->getTable().'_maintenance_id_tenant_fk');
            $table->dropIndex(['organization_id', 'maintenance_id']);
            $table->dropColumn('maintenance_id');
        });
        Schema::dropIfExists('log_maintenance_issues');
        Schema::dropIfExists('log_maintenance');
        Schema::dropIfExists('log_maintenance_plans');
        Schema::table('log_exceptions', function (Blueprint $table) {
            $table->dropForeign($table->getTable().'_duplicate_of_id_tenant_fk');
            $table->dropForeign(['cleared_by']);
            $table->dropIndex(['organization_id', 'resource_id', 'status']);
            $table->dropColumn(['category', 'impact', 'restriction', 'cleared_at', 'cleared_by', 'clearance_note', 'deferred_until', 'duplicate_of_id']);
        });
    }
};
