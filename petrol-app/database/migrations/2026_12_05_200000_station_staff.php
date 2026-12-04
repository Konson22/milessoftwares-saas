<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Station staff: attendance, pay and advances, per branch.
 *
 * Staff are the existing attendant records with a position (attendant,
 * cashier, supervisor, guard, ...) and a pay rate. Pay and advances paid
 * from the drawer leave it only when a second person approves, like a
 * drawer expense. An advance is recovered from later pay. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendants', function (Blueprint $table) {
            $table->string('position', 24)->default('attendant');
            $table->string('pay_basis', 16)->default('none');
            $table->unsignedBigInteger('pay_rate_minor')->nullable();
            $table->char('pay_currency', 3)->nullable();
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->uuid('staff_id')->nullable();
        });

        Schema::create('staff_attendance', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->foreignUuid('attendant_id')->constrained();
            $table->date('work_date');
            $table->string('status', 16);
            $table->string('note')->nullable();
            $table->uuid('recorded_by');
            $table->timestamps();
            $table->unique(['organization_id', 'attendant_id', 'work_date']);
            $table->index(['branch_id', 'work_date']);
        });

        Schema::create('staff_advances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->foreignUuid('attendant_id')->constrained();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('recovered_minor')->default(0);
            $table->string('paid_from', 16);
            $table->string('reason');
            $table->string('status', 16);
            $table->uuid('shift_id')->nullable();
            $table->uuid('requested_by');
            $table->uuid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'idempotency_key']);
            $table->index(['branch_id', 'status']);
            $table->index(['attendant_id', 'status']);
        });

        Schema::create('staff_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->foreignUuid('attendant_id')->constrained();
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedInteger('days_present')->default(0);
            $table->char('currency', 3);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('advance_minor')->default(0);
            $table->unsignedBigInteger('other_deductions_minor')->default(0);
            $table->unsignedBigInteger('net_minor');
            $table->string('paid_from', 16);
            $table->string('note')->nullable();
            $table->string('status', 16);
            $table->uuid('shift_id')->nullable();
            $table->uuid('recorded_by');
            $table->uuid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'idempotency_key']);
            $table->index(['branch_id', 'status']);
            $table->index(['attendant_id', 'period_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_payments');
        Schema::dropIfExists('staff_advances');
        Schema::dropIfExists('staff_attendance');
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropColumn('staff_id');
        });
        Schema::table('attendants', function (Blueprint $table) {
            $table->dropColumn(['position', 'pay_basis', 'pay_rate_minor', 'pay_currency']);
        });
    }
};
