<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase orders raised in Finance itself (RFQ 5.13.05, 5.5.15): prepared by one person,
 * approved by another, then held as a commitment (purchase_order_commitments, source 'finance')
 * and matched to bills. Orders from Miles Procurement keep arriving as commitments. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('number', 32);
            $table->foreignUuid('supplier_id')->constrained('suppliers');
            $table->foreignUuid('account_id')->constrained('accounts');
            $table->date('order_date');
            $table->text('description');
            $table->bigInteger('total_minor');
            $table->bigInteger('received_minor')->default(0);
            $table->boolean('three_way')->default(false);
            $table->string('status', 16);
            $table->uuid('prepared_by');
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('cancelled_reason')->nullable();
            $table->foreignUuid('commitment_id')->nullable()->constrained('purchase_order_commitments');
            $table->timestamps();
            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
