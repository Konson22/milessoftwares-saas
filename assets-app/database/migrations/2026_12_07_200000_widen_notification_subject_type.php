<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Fix (found by ADR-0039's PostgreSQL run): ADR-0036 notifies about
 * subject type "asset_reservation" (17 characters), longer than the 16 the
 * column allowed, so on PostgreSQL those notifications (booking affected,
 * overdue check-out) failed. 32 leaves room.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_notifications', function (Blueprint $table) {
            $table->string('subject_type', 32)->change();
        });
    }

    public function down(): void
    {
        Schema::table('log_notifications', function (Blueprint $table) {
            $table->string('subject_type', 16)->change();
        });
    }
};
