<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quotations, invoices and receipts for customers, and the workspace logo
 * printed on them.
 *
 * A quotation is an offer and touches no balance. An invoice, once issued,
 * adds its total to what the customer owes (a credit_entries row of kind
 * "invoice"), so the customer's balance stays the sum of one ledger. A
 * receipt is a customer payment entry: it gets its number, method and,
 * when it pays an invoice, the invoice it settles. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->string('type', 16);
            $table->string('number', 32);
            $table->string('status', 16);
            $table->foreignUuid('customer_id')->constrained();
            $table->char('currency', 3);
            $table->date('issue_date');
            $table->date('due_date')->nullable();
            $table->date('valid_until')->nullable();
            $table->unsignedInteger('tax_bps')->default(0);
            $table->bigInteger('subtotal_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->string('reference', 128)->nullable();
            $table->text('notes')->nullable();
            $table->uuid('quotation_id')->nullable();
            $table->uuid('created_by');
            $table->uuid('issued_by')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->uuid('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'type', 'number']);
            $table->index(['organization_id', 'branch_id', 'type', 'status']);
            $table->index(['customer_id', 'type']);
        });

        Schema::create('billing_document_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('billing_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('description');
            $table->string('unit', 16)->nullable();
            $table->unsignedBigInteger('quantity_milli');
            $table->unsignedBigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->timestamps();
        });

        Schema::table('credit_entries', function (Blueprint $table) {
            $table->string('number', 32)->nullable();
            $table->string('method', 32)->nullable();
            $table->uuid('billing_document_id')->nullable();
            $table->index(['billing_document_id']);
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('logo_path')->nullable();
            $table->string('address', 300)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('tax_id', 64)->nullable();
            $table->text('document_footer')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['logo_path', 'address', 'phone', 'email', 'tax_id', 'document_footer']);
        });
        Schema::table('credit_entries', function (Blueprint $table) {
            $table->dropIndex(['billing_document_id']);
            $table->dropColumn(['number', 'method', 'billing_document_id']);
        });
        Schema::dropIfExists('billing_document_lines');
        Schema::dropIfExists('billing_documents');
    }
};
