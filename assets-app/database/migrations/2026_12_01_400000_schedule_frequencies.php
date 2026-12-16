<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 3, additive: more frequencies for schedules and recurring
 * tasks: every N hours (schedules), every N days, fortnightly and
 * quarterly. The frequency column is widened (8 → 16, no data changes) and
 * an interval kept beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['log_schedules', 'log_task_series'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('frequency', 16)->change();
                $table->unsignedSmallInteger('interval')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['log_schedules', 'log_task_series'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('interval');
            });
        }
    }
};
