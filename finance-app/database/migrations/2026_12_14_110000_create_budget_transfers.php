<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget transfers (App\Finance\BudgetTransfers): budget moved between
 * expense accounts or months of one approved budget, approved by someone
 * else while budget approval is on. New table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('budget_id')->constrained('budgets')->cascadeOnDelete();
            $table->foreignUuid('from_account_id')->constrained('accounts');
            $table->unsignedSmallInteger('from_period');
            $table->foreignUuid('to_account_id')->constrained('accounts');
            $table->unsignedSmallInteger('to_period');
            $table->bigInteger('amount_minor');
            $table->string('reason', 500);
            // pending, applied or rejected
            $table->string('status', 16);
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'budget_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_transfers');
    }
};
