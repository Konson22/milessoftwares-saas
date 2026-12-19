<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll inside Finance (ADR-0045, replacing ADR-0010): the people paid, their
 * pay, statutory rules, runs, payslips, payments and the payroll audit trail.
 * Every table is prefixed payroll_ so payroll data can be kept apart from the
 * books (permissions, export, audit). Money is integer minor units.
 *
 * Nothing existed to carry over: payroll-app never reached production and
 * Finance's earlier payroll tables were empty when dropped. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_employees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('employee_number', 32);
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('work_email')->nullable();
            $table->uuid('branch_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->string('job_title')->nullable();
            $table->string('pay_basis', 16)->default('monthly'); // monthly | hourly
            $table->string('status', 16)->default('active');
            $table->date('hired_on');
            $table->date('left_on')->nullable();
            // Bank or mobile money account to pay into: encrypted.
            $table->text('payment_details')->nullable();
            $table->string('source_app', 32)->nullable();
            $table->string('source_reference', 64)->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'employee_number']);
            $table->unique(['organization_id', 'source_app', 'source_reference']);
            $table->index(['organization_id', 'status']);
        });

        // Basic pay from a date. Append-only: a change is a new row.
        Schema::create('payroll_employee_pay', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('employee_id')->constrained('payroll_employees');
            $table->date('effective_from');
            $table->bigInteger('amount_minor');
            $table->string('note')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();

            $table->unique(['employee_id', 'effective_from']);
        });

        Schema::create('payroll_components', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('name', 100);
            $table->string('kind', 16); // earning | deduction
            $table->string('calculation', 16); // fixed | percent
            $table->boolean('taxable')->default(true);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('payroll_employee_components', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('employee_id')->constrained('payroll_employees');
            $table->foreignUuid('pay_component_id')->constrained('payroll_components');
            $table->bigInteger('amount_minor')->nullable();
            $table->unsignedInteger('rate_bp')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        // Income tax bands and social security, from a date: data, not code.
        Schema::create('payroll_statutory_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->date('effective_from');
            $table->string('name', 100);
            $table->json('income_tax_bands');
            $table->unsignedInteger('social_security_employee_bp')->default(0);
            $table->unsignedInteger('social_security_employer_bp')->default(0);
            $table->bigInteger('social_security_cap_minor')->nullable();
            $table->boolean('social_security_deductible')->default(false);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();

            $table->unique(['organization_id', 'effective_from']);
        });

        Schema::create('payroll_timesheet_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('employee_id')->constrained('payroll_employees');
            $table->date('work_date');
            $table->decimal('hours', 5, 2);
            $table->string('kind', 16); // regular | overtime | leave | holiday
            $table->uuid('branch_id')->nullable();
            $table->string('source_app', 32);
            $table->string('source_reference', 128);
            $table->timestamps();

            $table->index(['organization_id', 'employee_id', 'work_date']);
        });

        // draft -> reviewed (optional) -> approved -> part_paid -> paid; approved -> reversed.
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('number', 32);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('pay_date');
            $table->string('status', 16);
            $table->char('currency', 3)->nullable();
            $table->unsignedInteger('headcount')->default(0);
            $table->bigInteger('earnings_minor')->default(0);
            $table->bigInteger('income_tax_minor')->default(0);
            $table->bigInteger('social_security_employee_minor')->default(0);
            $table->bigInteger('social_security_employer_minor')->default(0);
            $table->bigInteger('other_deductions_minor')->default(0);
            $table->bigInteger('net_minor')->default(0);
            $table->bigInteger('paid_minor')->default(0);
            $table->foreignUuid('prepared_by')->constrained('users');
            $table->timestampTz('prepared_at');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->timestampTz('reviewed_at')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users');
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUuid('paid_by')->nullable()->constrained('users');
            $table->timestampTz('paid_at')->nullable();
            $table->string('payment_method', 16)->nullable();
            $table->foreignUuid('reversed_by')->nullable()->constrained('users');
            $table->timestampTz('reversed_at')->nullable();
            $table->string('reversal_reason')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
        });
        // One live payroll per month: a reversed one no longer counts.
        DB::statement("CREATE UNIQUE INDEX payroll_runs_one_per_month ON payroll_runs (organization_id, period_start) WHERE status <> 'reversed'");

        Schema::create('payroll_payslips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->constrained('payroll_employees');
            // The person as they were on the run.
            $table->string('employee_number', 32);
            $table->string('employee_name');
            $table->string('job_title')->nullable();
            $table->uuid('branch_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->decimal('days_paid', 5, 2)->nullable();
            $table->decimal('hours_paid', 7, 2)->nullable();
            $table->bigInteger('basic_minor');
            $table->bigInteger('earnings_minor');
            $table->bigInteger('taxable_minor');
            $table->bigInteger('income_tax_minor');
            $table->bigInteger('social_security_employee_minor');
            $table->bigInteger('social_security_employer_minor');
            $table->bigInteger('other_deductions_minor');
            $table->bigInteger('net_minor');
            $table->json('lines');
            $table->timestamps();

            $table->unique(['payroll_run_id', 'employee_id']);
        });

        Schema::create('payroll_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('payroll_run_id')->constrained('payroll_runs');
            $table->string('number', 64);
            $table->string('method', 16);
            $table->date('paid_on');
            $table->string('reference', 100)->nullable();
            $table->bigInteger('amount_minor');
            $table->integer('headcount');
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
        });

        Schema::create('payroll_payslip_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('payroll_payment_id')->constrained('payroll_payments');
            $table->foreignUuid('payslip_id')->constrained('payroll_payslips');
            $table->bigInteger('amount_minor');
            $table->timestamps();

            // Each payslip is paid once.
            $table->unique('payslip_id');
        });

        // One-off amounts on one payslip of a draft run: a bonus, arrears, an advance recovered.
        Schema::create('payroll_run_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->constrained('payroll_employees');
            $table->string('kind', 16);
            $table->string('name', 100);
            $table->bigInteger('amount_minor');
            $table->boolean('taxable')->default(false);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();

            $table->index(['payroll_run_id', 'employee_id']);
        });

        // Who did what in Payroll. Kept apart from the books' audit trail: it carries pay.
        Schema::create('payroll_audit_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('action', 48);
            $table->string('subject_type', 32);
            $table->uuid('subject_id')->nullable();
            $table->string('subject_label');
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->string('user_name')->nullable();
            $table->json('details')->nullable();
            $table->timestampTz('created_at');

            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'subject_type', 'subject_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // An approved or paid run's payslips never change.
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION payroll_payslips_locked() RETURNS trigger AS $$
                DECLARE run_status varchar;
                BEGIN
                    SELECT status INTO run_status FROM payroll_runs WHERE id = COALESCE(OLD.payroll_run_id, NEW.payroll_run_id);
                    IF run_status IS NOT NULL AND run_status NOT IN ('draft', 'reviewed') THEN
                        RAISE EXCEPTION 'payslips of an approved payroll run never change';
                    END IF;
                    RETURN COALESCE(NEW, OLD);
                END;
                $$ LANGUAGE plpgsql
            SQL);
            DB::statement('CREATE TRIGGER payroll_payslips_locked BEFORE INSERT OR UPDATE OR DELETE ON payroll_payslips FOR EACH ROW EXECUTE FUNCTION payroll_payslips_locked()');
            DB::statement('ALTER TABLE payroll_runs ADD CONSTRAINT payroll_runs_balanced CHECK (earnings_minor = net_minor + income_tax_minor + social_security_employee_minor + other_deductions_minor)');
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION payroll_audit_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'the payroll audit trail is append-only';
                END;
                $$ LANGUAGE plpgsql
            SQL);
            DB::statement('CREATE TRIGGER payroll_audit_append_only BEFORE UPDATE OR DELETE ON payroll_audit_events FOR EACH ROW EXECUTE FUNCTION payroll_audit_append_only()');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS payroll_audit_append_only ON payroll_audit_events');
            DB::statement('DROP FUNCTION IF EXISTS payroll_audit_append_only()');
            DB::statement('DROP TRIGGER IF EXISTS payroll_payslips_locked ON payroll_payslips');
            DB::statement('DROP FUNCTION IF EXISTS payroll_payslips_locked()');
        }

        foreach (['payroll_audit_events', 'payroll_run_adjustments', 'payroll_payslip_payments', 'payroll_payments', 'payroll_payslips'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP INDEX IF EXISTS payroll_runs_one_per_month');
        foreach (['payroll_runs', 'payroll_timesheet_entries', 'payroll_statutory_rules', 'payroll_employee_components', 'payroll_components', 'payroll_employee_pay', 'payroll_employees'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
