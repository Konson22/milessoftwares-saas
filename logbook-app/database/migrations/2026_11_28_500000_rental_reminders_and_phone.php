<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0035 R3, additive: how many days before the agreed return the
 * upcoming-return reminder goes out, and the keys that make a phone's
 * handover or return safe to send twice (the second send changes nothing).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_rental_agreements', function (Blueprint $table) {
            $table->unsignedSmallInteger('remind_days_before')->default(2);
        });
        Schema::table('log_rental_items', function (Blueprint $table) {
            $table->uuid('handover_key')->nullable();
            $table->uuid('return_key')->nullable();
            $table->unique(['organization_id', 'handover_key']);
            $table->unique(['organization_id', 'return_key']);
        });
    }

    public function down(): void
    {
        Schema::table('log_rental_items', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'handover_key']);
            $table->dropUnique(['organization_id', 'return_key']);
            $table->dropColumn(['handover_key', 'return_key']);
        });
        Schema::table('log_rental_agreements', function (Blueprint $table) {
            $table->dropColumn('remind_days_before');
        });
    }
};
