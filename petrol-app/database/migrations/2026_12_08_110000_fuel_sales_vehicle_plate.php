<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The vehicle a sale filled and who drove it, when the attendant writes
 * them down (fleet and company bills). Optional; printed on the receipt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fuel_sales', function (Blueprint $table) {
            $table->string('vehicle_plate', 20)->nullable();
            $table->string('driver_name', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fuel_sales', function (Blueprint $table) {
            $table->dropColumn(['vehicle_plate', 'driver_name']);
        });
    }
};
