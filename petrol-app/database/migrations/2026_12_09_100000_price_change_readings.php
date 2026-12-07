<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The meter on each nozzle of a grade at the moment its price changed while
 * a shift was open (audit 2026-12-07, G1). Unbilled litres before the
 * reading are priced at the old price, after it at the new one. A reading
 * nobody took is estimated and flagged.
 *
 * Bills-only stations also post the cash-sold litres as metered sales
 * (fuel_sales.source = 'metered', G9); that column already exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_change_readings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id');
            $table->foreignUuid('shift_id')->constrained();
            $table->foreignUuid('nozzle_id')->constrained();
            $table->foreignUuid('price_id')->constrained('fuel_prices');
            $table->unsignedBigInteger('reading_milli');
            $table->boolean('estimated')->default(false);
            $table->uuid('recorded_by');
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->index(['shift_id', 'nozzle_id', 'recorded_at']);
            $table->unique(['price_id', 'nozzle_id']);
        });

        Schema::table('fuel_sales', function (Blueprint $table) {
            $table->index(['assignment_id', 'source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('fuel_sales', function (Blueprint $table) {
            $table->dropIndex(['assignment_id', 'source', 'status']);
        });
        Schema::dropIfExists('price_change_readings');
    }
};
