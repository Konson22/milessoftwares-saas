<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase B1, additive (brief §17): the permanent, searchable
 * movement history of assets, apart from the technical audit trail.
 *
 * One row per change of custody or location (or both), written by the
 * domain service that made it, with who asked, who approved and who did
 * it. Rows are never changed: on pgsql a trigger refuses UPDATE and DELETE
 * (as for log_audit_events). A mistake is answered by a correction row
 * pointing at the movement it corrects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_asset_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('log_resource_id');
            // issue, return, reassignment, relocation, transfer_dispatch, transfer_receipt,
            // repair_dispatch, repair_return, verification, retirement, disposal, correction.
            $table->string('kind', 20);
            $table->string('from_holder_type', 12)->nullable();
            $table->uuid('from_holder_id')->nullable();
            $table->string('from_holder', 200)->nullable();
            $table->string('to_holder_type', 12)->nullable();
            $table->uuid('to_holder_id')->nullable();
            $table->string('to_holder', 200)->nullable();
            $table->uuid('from_location_id')->nullable();
            $table->string('from_location', 300)->nullable();
            $table->uuid('to_location_id')->nullable();
            $table->string('to_location', 300)->nullable();
            // The asset's department (Central's) then: its branch follows from it.
            $table->uuid('from_department_id')->nullable();
            $table->uuid('to_department_id')->nullable();
            $table->timestampTz('occurred_at');
            $table->text('reason')->nullable();
            $table->uuid('initiated_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->uuid('executed_by')->nullable();
            // transfer, handover, replacement, maintenance, disposal, verification, register.
            $table->string('source_type', 16)->nullable();
            $table->uuid('source_id')->nullable();
            $table->string('source_reference', 40)->nullable();
            $table->uuid('corrects_id')->nullable();
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'corrects_id', 'log_asset_movements');
            $table->index(['organization_id', 'log_resource_id', 'occurred_at']);
            $table->index(['organization_id', 'occurred_at']);
            $table->index(['organization_id', 'kind', 'occurred_at']);
            $table->index(['organization_id', 'to_holder_type', 'to_holder_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // logbook_append_only() exists since the first Logbook migration.
            DB::unprepared('CREATE TRIGGER log_asset_movements_append_only BEFORE UPDATE OR DELETE ON log_asset_movements FOR EACH ROW EXECUTE FUNCTION logbook_append_only();');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_asset_movements');
    }
};
