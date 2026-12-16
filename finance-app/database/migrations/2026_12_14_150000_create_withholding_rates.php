<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Withholding tax on supplier payments (App\Finance\Withholding): rates the
 * organization sets (no rates are built in), with the dates they apply;
 * a supplier's usual rate; and what each supplier payment withheld.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withholding_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('code', 16);
            $table->string('name', 255);
            $table->unsignedInteger('rate_bp');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignUuid('withholding_rate_id')->nullable()->constrained();
        });

        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->foreignUuid('withholding_rate_id')->nullable()->constrained();
            $table->bigInteger('withheld_minor')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('withholding_rate_id');
            $table->dropColumn('withheld_minor');
        });
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('withholding_rate_id');
        });
        Schema::dropIfExists('withholding_rates');
    }
};
