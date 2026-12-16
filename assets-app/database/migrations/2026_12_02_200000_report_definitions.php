<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 5 (A13), additive: a report kept under a name (its view,
 * filters and period), private to its author or shared with every reader
 * of reports. Opening one always runs through the reader's own reach.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_report_definitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 120);
            $table->string('view', 24)->default('overview');
            $table->json('filters')->nullable();
            // A rolling period (last_7, this_month…) or fixed (the filters' own from and to).
            $table->string('period', 16)->default('fixed');
            // The view's own choices: the calendar's month, the measurement's field.
            $table->json('options')->nullable();
            $table->boolean('shared')->default(false);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            $table->index(['organization_id', 'created_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_report_definitions');
    }
};
