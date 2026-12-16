<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase D1, additive (brief §11, §23): configurable approval steps.
 *
 * - log_approval_rules: for a request type, optionally narrowed to a
 *   branch, department or asset category: one or two approval steps, each
 *   by a named member or by anyone holding the module's approve
 *   permission; how many days before a pending request is overdue, and
 *   who hears about it then (escalation).
 * - log_approval_decisions: each step decided on a record, by whom, when
 *   and why. Append-only (pgsql trigger). The record's own status changes
 *   only when the last step approves, or any step rejects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_approval_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // asset_request, transfer, policy_exception, maintenance, disposal.
            $table->string('request_type', 20);
            $table->uuid('branch_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->uuid('category_id')->nullable();
            $table->uuid('step1_approver_id')->nullable();
            $table->boolean('two_steps')->default(false);
            $table->uuid('step2_approver_id')->nullable();
            $table->unsignedSmallInteger('due_days')->default(3);
            $table->uuid('escalate_to')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
            $table->index(['organization_id', 'request_type', 'active']);
        });

        Schema::create('log_approval_decisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('subject_type', 20);
            $table->uuid('subject_id');
            $table->uuid('rule_id')->nullable();
            $table->unsignedTinyInteger('step');
            $table->string('decision', 8);
            $table->foreignUuid('decided_by')->constrained('users');
            $table->text('note')->nullable();
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'rule_id', 'log_approval_rules');
            $table->index(['organization_id', 'subject_type', 'subject_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_approval_rules ADD CONSTRAINT log_approval_rules_type_check
                    CHECK (request_type IN ('asset_request', 'transfer', 'policy_exception', 'maintenance', 'disposal'));
                ALTER TABLE log_approval_rules ADD CONSTRAINT log_approval_rules_due_check CHECK (due_days BETWEEN 1 AND 90);
                ALTER TABLE log_approval_decisions ADD CONSTRAINT log_approval_decisions_decision_check CHECK (decision IN ('approve', 'reject'));
                CREATE TRIGGER log_approval_decisions_append_only BEFORE UPDATE OR DELETE ON log_approval_decisions
                    FOR EACH ROW EXECUTE FUNCTION logbook_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_approval_decisions');
        Schema::dropIfExists('log_approval_rules');
    }
};
