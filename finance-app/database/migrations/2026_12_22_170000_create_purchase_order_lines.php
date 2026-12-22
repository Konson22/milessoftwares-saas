<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lines on an order raised in Finance, received line by line (RFQ 5.13.05). Quantities are in thousandths. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('purchase_order_id')->constrained('purchase_orders');
            $table->unsignedSmallInteger('position');
            $table->string('description', 255);
            $table->bigInteger('quantity_milli');
            $table->bigInteger('unit_minor');
            $table->bigInteger('amount_minor');
            $table->bigInteger('received_milli')->default(0);
            $table->timestamps();
            $table->index(['organization_id', 'purchase_order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_lines');
    }
};
