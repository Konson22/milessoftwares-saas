<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Items typed on quotations and invoices that are not a fuel grade or a
 * service: remembered with their last unit and price so they can be picked
 * next time. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name');
            $table->string('name_key');
            $table->string('unit', 16)->nullable();
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->char('currency', 3);
            $table->boolean('active')->default(true);
            $table->uuid('created_by');
            $table->timestamps();
            $table->unique(['organization_id', 'name_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_items');
    }
};
