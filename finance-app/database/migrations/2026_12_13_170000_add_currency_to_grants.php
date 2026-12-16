<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grants in the donor's currency (App\Finance\Grants): the agreement and
 * schedule in that currency, and each receipt's amount in it, from which
 * the grant's average rate is taken. Null: the books' currency, as before.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grants', function (Blueprint $table) {
            $table->string('currency', 3)->nullable();
        });
        Schema::table('grant_receipts', function (Blueprint $table) {
            // In the grant's currency (when it has one), same sign as amount_minor.
            $table->bigInteger('grant_amount_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('grant_receipts', function (Blueprint $table) {
            $table->dropColumn('grant_amount_minor');
        });
        Schema::table('grants', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
