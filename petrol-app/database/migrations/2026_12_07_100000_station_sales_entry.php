<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a station records its fuel sales: every sale on a phone or till, or
 * only the sales billed to a customer, the meters giving the rest as cash
 * the attendant collected. Stations work bills-only (how forecourts here
 * run); one that records every sale on a till switches back in Settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->string('sales_entry', 16)->default('bills_only');
        });
    }

    public function down(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->dropColumn('sales_entry');
        });
    }
};
