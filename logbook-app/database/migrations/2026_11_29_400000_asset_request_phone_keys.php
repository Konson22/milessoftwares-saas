<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0036 phase 5, additive: the phone's key on an asset request it
 * sent, so a resend after a lost reply returns the same request instead
 * of a second one (as ADR-0034 phase 4 did for issues and maintenance).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_asset_requests', function (Blueprint $table) {
            $table->uuid('client_key')->nullable();
            $table->unique(['organization_id', 'client_key']);
        });
    }

    public function down(): void
    {
        Schema::table('log_asset_requests', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'client_key']);
            $table->dropColumn('client_key');
        });
    }
};
