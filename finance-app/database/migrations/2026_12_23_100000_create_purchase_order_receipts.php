<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One delivery-note record per receipt on an order raised in Finance (RFQ 5.13.08). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('purchase_order_id')->constrained('purchase_orders');
            $table->string('reference', 100)->nullable();
            $table->date('received_on');
            $table->bigInteger('amount_minor');
            $table->json('lines')->nullable();
            $table->foreignUuid('received_by')->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'purchase_order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_receipts');
    }
};
