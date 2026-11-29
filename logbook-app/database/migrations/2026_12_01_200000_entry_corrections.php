<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 3 (A11), additive: a reviewed or finalized entry is
 * corrected through a correction request with its reason. The entry goes
 * back to its author as returned; their resubmission is a new revision,
 * reviewed again. The request keeps the revision it corrected and the one
 * that corrected it. Nothing earlier is overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_entry_corrections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('log_entry_id');
            $table->unsignedInteger('revision');
            $table->string('reason', 1000);
            $table->foreignUuid('requested_by')->constrained('users');
            $table->string('requested_by_name', 120);
            $table->timestampTz('requested_at');
            $table->unsignedInteger('corrected_revision')->nullable();
            $table->timestampTz('corrected_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_entry_id', 'log_entries');
            $table->index(['organization_id', 'log_entry_id', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_entry_corrections');
    }
};
