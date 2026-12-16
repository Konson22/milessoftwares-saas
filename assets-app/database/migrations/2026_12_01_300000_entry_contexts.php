<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 3 (A12), additive: the record an entry was started from
 * (a check-out, booking, rental item or trip), so the entry appears on that
 * record. Its asset, opening reading and reference were filled from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_entries', function (Blueprint $table) {
            $table->string('context_type', 20)->nullable();
            $table->uuid('context_id')->nullable();
            $table->index(['organization_id', 'context_type', 'context_id']);
        });
    }

    public function down(): void
    {
        Schema::table('log_entries', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'context_type', 'context_id']);
            $table->dropColumn(['context_type', 'context_id']);
        });
    }
};
