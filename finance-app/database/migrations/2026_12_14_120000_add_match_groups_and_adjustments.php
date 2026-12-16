<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank reconciliation (App\Finance\Reconciliation):
 *
 * - Match groups: several statement lines and/or several ledger lines
 *   matched together when their totals agree (one deposit for many
 *   receipts, one payment the bank split). Statement lines point at their
 *   group; ledger lines cleared by a group are listed in bank_cleared_lines
 *   (each at most once).
 * - Adjustment approval: when the organization turns it on, a statement
 *   line entered in the books is first proposed (account, memo, who), and
 *   someone else posts it.
 *
 * Additive only; existing one-to-one matches are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_match_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained();
            $table->foreignUuid('matched_by')->constrained('users');
            $table->timestamp('matched_at');
            $table->index(['organization_id', 'account_id']);
        });

        Schema::create('bank_cleared_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('bank_match_group_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('journal_line_id')->unique()->constrained();
        });

        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->foreignUuid('bank_match_group_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('adjustment_account_id')->nullable()->constrained('accounts');
            $table->string('adjustment_memo', 255)->nullable();
            $table->foreignUuid('adjustment_by')->nullable()->constrained('users');
            $table->timestamp('adjustment_at')->nullable();
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('bank_adjustment_approval')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('bank_adjustment_approval');
        });
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_match_group_id');
            $table->dropConstrainedForeignId('adjustment_account_id');
            $table->dropConstrainedForeignId('adjustment_by');
            $table->dropColumn(['adjustment_memo', 'adjustment_at']);
        });
        Schema::dropIfExists('bank_cleared_lines');
        Schema::dropIfExists('bank_match_groups');
    }
};
