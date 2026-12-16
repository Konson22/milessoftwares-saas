<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Widens log_sequences.code from 12 to 40 characters (non-destructive).
 * The codes "investigation" (ADR-0029), "asset_request" and
 * "asset_checkout" (ADR-0036) are longer than 12: on PostgreSQL the first
 * reference of each failed with "value too long". SQLite, used by the
 * tests, does not enforce the length, so nothing caught it. The column
 * is only made longer; no row changes, and rollback is not offered
 * (shortening could truncate the codes in use).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_sequences', function (Blueprint $table) {
            $table->string('code', 40)->change();
        });
    }

    public function down(): void
    {
        // Kept wide: see above.
    }
};
