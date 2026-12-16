<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff advances (App\Finance\Advances):
 *
 * - staff_members: the people Finance pays advances to (a payroll
 *   reference may be kept for later linking).
 * - payment_requests.staff_member_id: who an advance request is for.
 * - staff_advances: the register, one row per advance paid out, with the
 *   date it must be accounted for by and how much has been settled.
 * - advance_settlements: an accounting for an advance (expenses with their
 *   dimensions plus any cash returned) or a write-off, waiting for someone
 *   else's approval and posted when approved.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 255);
            $table->string('staff_number', 64)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone', 64)->nullable();
            $table->string('payroll_reference', 64)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'staff_number']);
            $table->index(['organization_id', 'name']);
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->foreignUuid('staff_member_id')->nullable()->constrained();
        });

        Schema::create('staff_advances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('number', 32);
            $table->foreignUuid('staff_member_id')->constrained();
            $table->foreignUuid('payment_request_id')->unique()->constrained();
            $table->string('purpose', 255);
            $table->bigInteger('amount_minor');
            $table->bigInteger('settled_minor')->default(0);
            $table->date('paid_on');
            $table->date('due_on');
            $table->string('status', 16)->default('open');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'status', 'due_on']);
        });

        Schema::create('advance_settlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('staff_advance_id')->constrained();
            $table->string('kind', 16);
            $table->string('status', 16)->default('pending');
            $table->date('settled_on');
            $table->json('lines')->nullable();
            $table->bigInteger('expenses_minor')->default(0);
            $table->bigInteger('refund_minor')->default(0);
            $table->foreignUuid('refund_account_id')->nullable()->constrained('accounts');
            $table->bigInteger('total_minor');
            $table->string('note', 500)->nullable();
            $table->foreignUuid('submitted_by')->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->string('budget_override', 500)->nullable();
            $table->foreignUuid('journal_id')->nullable()->constrained();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_settlements');
        Schema::dropIfExists('staff_advances');
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('staff_member_id');
        });
        Schema::dropIfExists('staff_members');
    }
};
