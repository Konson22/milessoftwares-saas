<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a person's pay is charged: one cost centre, project and grant, kept
 * on the person and copied onto each payslip when a run is prepared.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['payroll_employees', 'payroll_payslips'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->uuid('cost_centre_id')->nullable();
                $table->uuid('project_id')->nullable();
                $table->uuid('grant_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['payroll_employees', 'payroll_payslips'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['cost_centre_id', 'project_id', 'grant_id']);
            });
        }
    }
};
