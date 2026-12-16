<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bill approval (App\Finance\BillApprovals): when the organization turns it
 * on, a bill entered by hand waits here, outside the books, payables, ageing
 * and budgets, until it is approved; then it is recorded as a bill. Off by
 * default: bills are recorded at once, as before. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('bill_approval')->default(false);
            $table->bigInteger('bill_approval_threshold_minor')->nullable();
        });

        Schema::create('bill_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('number', 32);
            $table->string('status', 16);
            $table->foreignUuid('supplier_id')->constrained('suppliers');
            $table->date('bill_date');
            $table->date('due_on')->nullable();
            $table->string('supplier_reference', 64)->nullable();
            $table->string('memo')->nullable();
            // In the bill's currency; null: the books'.
            $table->string('currency', 3)->nullable();
            $table->decimal('exchange_rate', 20, 10)->nullable();
            // Account, tax code and dimension ids with amounts in the bill's currency.
            $table->json('lines');
            $table->bigInteger('tax_minor')->default(0);
            // In the books' currency, tax included: what the approval rules are compared with.
            $table->bigInteger('total_minor');
            $table->unsignedSmallInteger('approvals_required')->default(1);
            $table->foreignUuid('submitted_by')->constrained('users');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignUuid('bill_id')->nullable()->constrained('bills');
            $table->uuid('corrects_id')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'status']);
        });
        // After the table exists: PostgreSQL needs its primary key before a key can point at it.
        Schema::table('bill_drafts', function (Blueprint $table) {
            $table->foreign('corrects_id')->references('id')->on('bill_drafts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_drafts');
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['bill_approval', 'bill_approval_threshold_minor']);
        });
    }
};
