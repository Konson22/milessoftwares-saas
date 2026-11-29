<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0037 phase 4 (A7), additive: warning and critical bands for a
 * sheet's number field, for one asset, a type or category of asset, or
 * the whole sheet, and what happens automatically when a reading reaches
 * them (notify, maintenance request, restrict the asset).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_sheet_thresholds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('log_sheet_id');
            $table->string('field', 64);
            $table->uuid('resource_id')->nullable();
            $table->string('resource_type', 48)->nullable();
            $table->decimal('warn_min', 18, 4)->nullable();
            $table->decimal('warn_max', 18, 4)->nullable();
            $table->decimal('critical_min', 18, 4)->nullable();
            $table->decimal('critical_max', 18, 4)->nullable();
            // When the actions run: at the warning band or only past a critical limit.
            $table->string('act_on', 10)->default('critical');
            $table->json('notify')->nullable();
            $table->boolean('maintenance')->default(false);
            $table->string('restrict', 16)->default('none');
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_sheet_id', 'log_sheets');
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            $table->index(['organization_id', 'log_sheet_id', 'field']);
        });
        Schema::table('log_exceptions', function (Blueprint $table) {
            $table->uuid('threshold_id')->nullable();
            $table->string('band', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('log_exceptions', function (Blueprint $table) {
            $table->dropColumn(['threshold_id', 'band']);
        });
        Schema::dropIfExists('log_sheet_thresholds');
    }
};
