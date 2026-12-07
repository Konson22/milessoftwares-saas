<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash custody fixes (audit 2026-12-07, G7): a deposit refused after it
 * left the safe stays in transit until the safe custodian counts what came
 * back. G12: hand-ins recorded by the cashier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_deposits', function (Blueprint $table) {
            $table->boolean('return_pending')->default(false);
            $table->bigInteger('returned_minor')->nullable();
            $table->uuid('returned_by')->nullable();
            $table->timestamp('returned_at')->nullable();
        });

        // G12: a hand-in the cashier recorded and counted for an attendant
        // without a phone. The attendant may acknowledge it later (or sign
        // the printed slip).
        Schema::table('cash_transfers', function (Blueprint $table) {
            $table->boolean('recorded_by_cashier')->default(false);
            $table->timestamp('acknowledged_at')->nullable();
            // G13: a confirmed transfer reversed by a second person.
            $table->uuid('reversed_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason', 250)->nullable();
            // G14: foreign cash handed in to settle what the attendant owes in
            // the books currency, at the station rate in force when counted.
            $table->string('settles_currency', 3)->nullable();
            $table->bigInteger('settles_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cash_transfers', function (Blueprint $table) {
            $table->dropColumn(['recorded_by_cashier', 'acknowledged_at', 'reversed_by', 'reversed_at', 'reversal_reason', 'settles_currency', 'settles_minor']);
        });
        Schema::table('bank_deposits', function (Blueprint $table) {
            $table->dropColumn(['return_pending', 'returned_minor', 'returned_by', 'returned_at']);
        });
    }
};
