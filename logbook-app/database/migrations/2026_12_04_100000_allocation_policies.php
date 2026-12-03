<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase A, additive: allocation limits and policy exceptions.
 *
 * - log_allocation_rules: how many assets of a category one employee may
 *   hold at once, for the whole organization, a branch or a department,
 *   optionally one position. Rules are versioned: a change closes the old
 *   version (effective_to) and adds the next one (replaces_id); nothing is
 *   edited in place, so earlier decisions stay explainable.
 * - log_policy_exceptions: a justified, approved permission to go over a
 *   rule's limit by one allocation, for one holder and category (and
 *   optionally one asset), from a day to an expiry day.
 * - log_resource_assignments: allocation type, the exception an
 *   allocation was made under, and a flag when that exception expires or
 *   is revoked (the allocation is never ended by the system).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_allocation_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('category_id');
            $table->string('name', 160);
            // organization, branch or department (Central's ids).
            $table->string('scope_type', 12)->default('organization');
            $table->uuid('scope_id')->nullable();
            // Central's position (job title); null = everyone in scope.
            $table->uuid('position_id')->nullable();
            $table->unsignedSmallInteger('max_active');
            $table->boolean('allow_exceptions')->default(true);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->uuid('replaces_id')->nullable();
            $table->string('notes', 2000)->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
            TenantSchema::foreign($table, 'replaces_id', 'log_allocation_rules');
            $table->index(['organization_id', 'category_id', 'effective_from']);
        });

        Schema::create('log_policy_exceptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->uuid('rule_id');
            $table->uuid('category_id');
            // user (a member, by account) or person (a profile without a login).
            $table->string('holder_type', 8);
            $table->uuid('holder_id');
            $table->uuid('log_resource_id')->nullable();
            $table->text('justification');
            $table->string('status', 12)->default('pending');
            $table->date('effective_from');
            $table->date('expires_on');
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('approver_id')->nullable()->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users');
            $table->timestampTz('revoked_at')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'rule_id', 'log_allocation_rules');
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'holder_type', 'holder_id', 'status']);
            $table->index(['organization_id', 'status', 'expires_on']);
        });

        Schema::table('log_resource_assignments', function (Blueprint $table) {
            // individual, shared, temporary, replacement (custodian rows; null on operators).
            $table->string('allocation_type', 12)->nullable();
            $table->uuid('policy_exception_id')->nullable();
            $table->timestampTz('flagged_at')->nullable();
            $table->string('flag_reason', 300)->nullable();
            TenantSchema::foreign($table, 'policy_exception_id', 'log_policy_exceptions');
            $table->index(['organization_id', 'policy_exception_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE log_allocation_rules ADD CONSTRAINT log_allocation_rules_scope_check CHECK (scope_type IN ('organization', 'branch', 'department') AND (scope_type = 'organization') = (scope_id IS NULL))");
            DB::statement('ALTER TABLE log_allocation_rules ADD CONSTRAINT log_allocation_rules_limit_check CHECK (max_active >= 0)');
            DB::statement('ALTER TABLE log_allocation_rules ADD CONSTRAINT log_allocation_rules_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from - 1)');
            DB::statement("ALTER TABLE log_policy_exceptions ADD CONSTRAINT log_policy_exceptions_status_check CHECK (status IN ('pending', 'approved', 'rejected', 'expired', 'closed', 'revoked', 'cancelled'))");
            DB::statement("ALTER TABLE log_policy_exceptions ADD CONSTRAINT log_policy_exceptions_holder_check CHECK (holder_type IN ('user', 'person'))");
            DB::statement('ALTER TABLE log_policy_exceptions ADD CONSTRAINT log_policy_exceptions_dates_check CHECK (expires_on >= effective_from)');
            DB::statement("ALTER TABLE log_resource_assignments ADD CONSTRAINT log_resource_assignments_allocation_type_check CHECK (allocation_type IS NULL OR allocation_type IN ('individual', 'shared', 'temporary', 'replacement'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE log_resource_assignments DROP CONSTRAINT IF EXISTS log_resource_assignments_allocation_type_check');
        }
        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->dropForeign('log_resource_assignments_policy_exception_id_tenant_fk');
            $table->dropIndex(['organization_id', 'policy_exception_id']);
            $table->dropColumn(['allocation_type', 'policy_exception_id', 'flagged_at', 'flag_reason']);
        });
        Schema::dropIfExists('log_policy_exceptions');
        Schema::dropIfExists('log_allocation_rules');
    }
};
