<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A staff advance recovered from pay: the payroll deduction names the advance
 * (payroll_run_adjustments.staff_advance_id) and, once the run is approved,
 * a settlement of kind "payroll" points back at the run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_run_adjustments', function (Blueprint $table) {
            $table->uuid('staff_advance_id')->nullable()->index();
        });
        Schema::table('advance_settlements', function (Blueprint $table) {
            $table->uuid('payroll_run_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('advance_settlements', function (Blueprint $table) {
            $table->dropColumn('payroll_run_id');
        });
        Schema::table('payroll_run_adjustments', function (Blueprint $table) {
            $table->dropColumn('staff_advance_id');
        });
    }
};
