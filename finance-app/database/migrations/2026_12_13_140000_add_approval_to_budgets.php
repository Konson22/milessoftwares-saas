<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget approval (App\Finance\BudgetApprovals): when the organization turns
 * it on, a budget is a draft until it is submitted and someone else approves
 * it; only approved budgets count for budget control and the dashboard. Off
 * by default. Budgets that exist already are in use, so they are approved
 * (no approver named). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('budget_approval')->default(false);
        });

        Schema::table('budgets', function (Blueprint $table) {
            $table->string('status', 16)->default('approved');
            $table->foreignUuid('submitted_by')->nullable()->constrained('users');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            // Why it was returned to draft (by the approver, or when revised).
            $table->string('status_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['status', 'submitted_at', 'approved_at', 'status_note']);
        });
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('budget_approval');
        });
    }
};
