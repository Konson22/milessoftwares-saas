<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fuel the station delivers: its delivery vehicles, and customers' orders.
 * An order is taken, given a vehicle and a driver, loaded at a pump (that
 * loading is the sale, billed to the customer's account, so the meters and
 * the tanks stay right), delivered, and paid on account or in cash on
 * delivery (a customer payment into the cashier's drawer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_vehicles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id')->index();
            $table->string('name', 80);
            $table->string('plate', 32);
            $table->unsignedBigInteger('capacity_milli')->nullable();
            $table->foreignUuid('driver_id')->nullable()->constrained('attendants')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'plate']);
        });

        Schema::create('fuel_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id');
            $table->string('number', 32);
            $table->foreignUuid('customer_id')->constrained();
            $table->foreignUuid('fuel_product_id')->constrained();
            $table->unsignedBigInteger('ordered_milli');
            $table->string('address', 255);
            $table->string('contact_phone', 40)->nullable();
            $table->timestamp('wanted_at')->nullable();
            $table->string('payment', 16)->default('account');
            $table->string('status', 16)->default('requested');
            $table->foreignUuid('vehicle_id')->nullable()->constrained('delivery_vehicles')->nullOnDelete();
            $table->foreignUuid('driver_id')->nullable()->constrained('attendants')->nullOnDelete();
            $table->timestamp('scheduled_for')->nullable();
            $table->foreignUuid('fuel_sale_id')->nullable()->constrained('fuel_sales')->nullOnDelete();
            $table->unsignedBigInteger('loaded_milli')->nullable();
            $table->bigInteger('total_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamp('loaded_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('received_by', 120)->nullable();
            $table->string('delivery_note', 255)->nullable();
            $table->bigInteger('paid_minor')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->uuid('created_by');
            $table->timestamps();
            $table->unique(['organization_id', 'number']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fuel_orders');
        Schema::dropIfExists('delivery_vehicles');
    }
};
