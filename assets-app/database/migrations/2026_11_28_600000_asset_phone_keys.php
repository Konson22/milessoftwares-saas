<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0034 phase 4, additive: the phone's key on an issue or maintenance
 * request it raised, so a resend after a lost reply returns the same
 * record instead of a second one.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['log_exceptions', 'log_maintenance'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->uuid('client_key')->nullable();
                $table->unique(['organization_id', 'client_key']);
            });
        }
    }

    public function down(): void
    {
        foreach (['log_exceptions', 'log_maintenance'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['organization_id', 'client_key']);
                $table->dropColumn('client_key');
            });
        }
    }
};
