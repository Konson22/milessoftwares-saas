<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 1, additive:
 *
 * - log_categories: logbook categories per workspace (General operations,
 *   Vehicle operations, ... and custom ones), for organising, filtering
 *   and template packages. Logbooks and log sheets may carry one.
 * - log_sheets.effective_from/to: the days a sheet takes entries and
 *   expects them.
 * - log_sheet_assignments: who a log sheet is for (a person, department,
 *   position, the custodians or operators of its assets, a location, an
 *   asset, an asset category, a shift), from a day, until a day. Rows are
 *   ended, never deleted: they are the assignment history.
 * - log_schedules.responsibility: how expected entries are made and met
 *   (shared, individual, asset, department, shift). Every existing
 *   schedule is "shared", which is exactly today's behaviour.
 * - log_schedule_occurrences.subject_key / department_id / shift_id: one
 *   occurrence per subject (person, asset, department or shift), so the
 *   unique key widens to (schedule, day, slot, subject). Existing rows get
 *   the empty subject and keep their key.
 * - log_occurrence_assignees: who may meet an occurrence and is reminded
 *   (snapshot at generation); none means whoever may write on the sheet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('key', 40)->nullable();
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'name']);
        });

        Schema::table('logbooks', function (Blueprint $table) {
            $table->uuid('category_id')->nullable();
            TenantSchema::foreign($table, 'category_id', 'log_categories');
        });
        Schema::table('log_sheets', function (Blueprint $table) {
            $table->uuid('category_id')->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            TenantSchema::foreign($table, 'category_id', 'log_categories');
        });

        Schema::create('log_sheet_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('log_sheet_id');
            $table->string('target_type', 12);
            // Empty for "custodians" and "operators" (of the sheet's assets).
            $table->string('target_id', 64)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('ended_by')->nullable()->constrained('users');
            $table->timestampTz('ended_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_sheet_id', 'log_sheets');
            $table->index(['organization_id', 'log_sheet_id', 'starts_on']);
        });

        Schema::table('log_schedules', function (Blueprint $table) {
            $table->string('responsibility', 12)->default('shared');
        });

        Schema::table('log_schedule_occurrences', function (Blueprint $table) {
            $table->string('subject_key', 80)->default('');
            $table->uuid('department_id')->nullable();
            $table->uuid('shift_id')->nullable();
        });
        Schema::table('log_schedule_occurrences', function (Blueprint $table) {
            $table->dropUnique(['schedule_id', 'occurs_on', 'slot']);
            $table->unique(['schedule_id', 'occurs_on', 'slot', 'subject_key']);
        });

        Schema::create('log_occurrence_assignees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('occurrence_id');
            $table->foreignUuid('user_id')->constrained('users');
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'occurrence_id', 'log_schedule_occurrences');
            $table->unique(['occurrence_id', 'user_id']);
            $table->index(['organization_id', 'user_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE log_sheet_assignments ADD CONSTRAINT log_sheet_assignments_target_check
                CHECK (target_type IN ('user','department','position','custodian','operator','location','asset','category','shift'))");
            DB::statement('ALTER TABLE log_sheet_assignments ADD CONSTRAINT log_sheet_assignments_period_check CHECK (ends_on IS NULL OR ends_on >= starts_on)');
            DB::statement("ALTER TABLE log_schedules ADD CONSTRAINT log_schedules_responsibility_check
                CHECK (responsibility IN ('shared','individual','asset','department','shift'))");
            DB::statement('ALTER TABLE log_sheets ADD CONSTRAINT log_sheets_effective_check CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_occurrence_assignees');
        // Several occurrences per slot cannot go back to one: keep only the empty subject's.
        DB::table('log_schedule_occurrences')->where('subject_key', '!=', '')->delete();
        Schema::table('log_schedule_occurrences', function (Blueprint $table) {
            $table->dropUnique(['schedule_id', 'occurs_on', 'slot', 'subject_key']);
            $table->unique(['schedule_id', 'occurs_on', 'slot']);
            $table->dropColumn(['subject_key', 'department_id', 'shift_id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE log_schedules DROP CONSTRAINT IF EXISTS log_schedules_responsibility_check');
            DB::statement('ALTER TABLE log_sheets DROP CONSTRAINT IF EXISTS log_sheets_effective_check');
        }
        Schema::table('log_schedules', fn (Blueprint $table) => $table->dropColumn('responsibility'));
        Schema::dropIfExists('log_sheet_assignments');
        Schema::table('log_sheets', function (Blueprint $table) {
            $table->dropForeign('log_sheets_category_id_tenant_fk');
            $table->dropColumn(['category_id', 'effective_from', 'effective_to']);
        });
        Schema::table('logbooks', function (Blueprint $table) {
            $table->dropForeign('logbooks_category_id_tenant_fk');
            $table->dropColumn('category_id');
        });
        Schema::dropIfExists('log_categories');
    }
};
