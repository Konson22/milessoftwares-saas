<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 6 (brief §45 D), additive: a later entry that reports a
 * problem already open on the same asset is linked to that issue instead
 * of opening a second one. One row per issue and entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_exception_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('exception_id');
            $table->uuid('log_entry_id');
            // The answer as it was recorded on that entry.
            $table->string('recorded_value', 500)->nullable();
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'exception_id', 'log_exceptions');
            TenantSchema::foreign($table, 'log_entry_id', 'log_entries');
            $table->unique(['organization_id', 'exception_id', 'log_entry_id']);
            $table->index(['organization_id', 'log_entry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_exception_entries');
    }
};
