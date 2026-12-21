<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Where pay is charged, split by percentage (RFQ 5.9.10). A person has allocation
 * lines from a date (each a cost centre, project and grant with a share in basis
 * points, 10000 = 100%); a payslip keeps the lines it was worked out with, so a
 * later change never moves a past run's cost. Additive: the single allocation
 * already on employees and payslips stays and is copied as one 100% line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('employee_id');
            $table->uuid('cost_centre_id')->nullable();
            $table->uuid('project_id')->nullable();
            $table->uuid('grant_id')->nullable();
            $table->unsignedSmallInteger('percent_bp');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'employee_id', 'effective_from']);
        });

        Schema::create('payroll_payslip_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('payroll_payslip_id')->index();
            $table->uuid('cost_centre_id')->nullable();
            $table->uuid('project_id')->nullable();
            $table->uuid('grant_id')->nullable();
            $table->unsignedSmallInteger('percent_bp');
            $table->timestamps();
        });

        // The one allocation people have today becomes one line at 100%.
        $now = now();
        DB::table('payroll_employees')
            ->where(fn ($query) => $query->whereNotNull('cost_centre_id')->orWhereNotNull('project_id')->orWhereNotNull('grant_id'))
            ->orderBy('id')
            ->each(function ($employee) use ($now) {
                DB::table('payroll_allocations')->insert([
                    'id' => (string) Str::uuid(),
                    'organization_id' => $employee->organization_id,
                    'employee_id' => $employee->id,
                    'cost_centre_id' => $employee->cost_centre_id,
                    'project_id' => $employee->project_id,
                    'grant_id' => $employee->grant_id,
                    'percent_bp' => 10000,
                    'effective_from' => $employee->hired_on,
                    'effective_to' => null,
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_allocations');
        Schema::dropIfExists('payroll_allocations');
    }
};
