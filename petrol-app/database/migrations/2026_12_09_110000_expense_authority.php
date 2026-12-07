<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spending authority (audit 2026-12-07, G2–G4, G10, G11, G13).
 *
 * - expense_policies: per currency, organisation default (branch null) or a
 *   branch override, with effective dates. A cashier may authorise alone up
 *   to `cashier_limit_minor` per expense and `cashier_daily_minor` a day; a
 *   branch manager approves up to `manager_limit_minor`; above that only the
 *   owner or an organisation-wide approver.
 * - Approval and payment are separate: approval moves no cash; payment takes
 *   it out of the open drawer, once, never more than approved, never below
 *   what the drawer holds.
 * - expense_approvals keeps every action (request, approval, refusal,
 *   clarification, payment, reversal, cancellation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id')->nullable();
            $table->string('currency', 3);
            $table->bigInteger('cashier_limit_minor')->default(0);
            $table->bigInteger('cashier_daily_minor')->nullable();
            $table->bigInteger('manager_limit_minor')->nullable();
            $table->boolean('receipt_required')->default(false);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->uuid('created_by');
            $table->timestamps();
            $table->index(['branch_id', 'currency', 'effective_to']);
        });

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->boolean('always_approve')->default(false);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->string('reference', 32)->nullable();
            $table->bigInteger('requested_minor')->nullable();
            $table->bigInteger('approved_minor')->nullable();
            $table->bigInteger('paid_minor')->default(0);
            $table->string('required_level', 16)->nullable();
            $table->boolean('self_authorised')->default(false);
            $table->json('policy_snapshot')->nullable();
            $table->uuid('paid_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->uuid('paid_shift_id')->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('no_receipt_reason')->nullable();
            $table->uuid('reversed_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason')->nullable();
            $table->index(['recorded_by', 'approval_status', 'incurred_on']);
            $table->index(['branch_id', 'payment_status']);
        });

        Schema::create('expense_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id');
            $table->foreignUuid('expense_id')->constrained()->cascadeOnDelete();
            $table->string('action', 24);
            $table->string('level', 16)->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->string('note')->nullable();
            $table->uuid('acted_by');
            $table->timestamp('acted_at');
            $table->timestamps();
            $table->index(['expense_id', 'acted_at']);
        });

        // Existing rows. Drawer claims were marked "paid" when recorded, even
        // while they waited: a pending or refused one never left the drawer.
        DB::table('expenses')->where('paid_from', 'cash')->whereIn('approval_status', ['pending', 'rejected'])->update(['payment_status' => 'unpaid']);
        // An approved drawer expense left the drawer at approval.
        DB::table('expenses')->where('paid_from', 'cash')->where('approval_status', 'approved')
            ->update(['payment_status' => 'paid', 'paid_minor' => DB::raw('amount_minor'), 'paid_at' => DB::raw('approved_at'), 'paid_by' => DB::raw('approved_by'), 'paid_shift_id' => DB::raw('shift_id')]);
        DB::table('expenses')->whereNull('requested_minor')->update(['requested_minor' => DB::raw('amount_minor')]);
        DB::table('expenses')->whereIn('approval_status', ['approved', 'recorded'])->whereNull('approved_minor')->update(['approved_minor' => DB::raw('amount_minor')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_approvals');
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['recorded_by', 'approval_status', 'incurred_on']);
            $table->dropIndex(['branch_id', 'payment_status']);
            $table->dropColumn(['reference', 'requested_minor', 'approved_minor', 'paid_minor', 'required_level', 'self_authorised', 'policy_snapshot',
                'paid_by', 'paid_at', 'paid_shift_id', 'receipt_path', 'no_receipt_reason', 'reversed_by', 'reversed_at', 'reversal_reason']);
        });
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropColumn('always_approve');
        });
        Schema::dropIfExists('expense_policies');
    }
};
