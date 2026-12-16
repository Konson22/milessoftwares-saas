<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier accounts (App\Finance\SupplierAccounts):
 *
 * - suppliers.payment_terms_days: a bill entered without a due date is due
 *   that many days after its date.
 * - supplier_credit_applications: a credit (or debit note) left on account
 *   set against a bill later. Payments left on account are set against
 *   bills as bill_payments rows, as when they were made.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
        });

        Schema::create('supplier_credit_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('supplier_credit_id')->constrained();
            $table->foreignUuid('bill_id')->constrained();
            $table->bigInteger('amount_minor');
            $table->foreignUuid('applied_by')->constrained('users');
            $table->timestamp('applied_at');
            $table->index(['organization_id', 'bill_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_credit_applications');
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('payment_terms_days');
        });
    }
};
