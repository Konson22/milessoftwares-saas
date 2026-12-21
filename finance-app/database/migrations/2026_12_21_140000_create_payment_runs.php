<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled payment runs (RFQ 5.5.10): a date on which the bills due by another date are
 * raised as payment requests, one per supplier, which then go through review and approval
 * as any request does. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('number', 32);
            $table->string('name');
            $table->date('run_on');
            $table->date('due_by');
            $table->uuid('account_id');
            $table->string('status', 16)->default('scheduled');
            $table->uuid('created_by');
            $table->timestamp('raised_at')->nullable();
            $table->json('result')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'number']);
            $table->index(['status', 'run_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_runs');
    }
};
