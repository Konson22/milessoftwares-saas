<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0033 D1: personnel profiles. One per person in a workspace, with or
 * without a Miles Softwares account. Identity, membership, departments and
 * positions stay Central's; this keeps what Logbook needs about the person
 * at work. A profile without an account can be named in records but never
 * submits, reviews or approves (that needs signing in).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_people', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // The Central account (OIDC subject). No foreign key: a member may have a
            // profile before their first visit to Logbook creates their users row.
            $table->uuid('user_id')->nullable();
            $table->string('name', 160);
            $table->string('employee_id', 40)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('phone', 40)->nullable();
            // Central's department and position (job title), by id.
            $table->uuid('department_id')->nullable();
            $table->uuid('position_id')->nullable();
            $table->uuid('supervisor_id')->nullable();
            // active, on_leave, suspended, left.
            $table->string('employment_status', 12)->default('active');
            $table->string('notes', 2000)->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'supervisor_id', 'log_people');
            $table->unique(['organization_id', 'user_id']);
            $table->unique(['organization_id', 'employee_id']);
            $table->index(['organization_id', 'name']);
            $table->index(['organization_id', 'department_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE log_people ADD CONSTRAINT log_people_status_check CHECK (employment_status IN ('active', 'on_leave', 'suspended', 'left'))");
            DB::statement('ALTER TABLE log_people ADD CONSTRAINT log_people_not_own_supervisor CHECK (supervisor_id IS NULL OR supervisor_id <> id)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_people');
    }
};
