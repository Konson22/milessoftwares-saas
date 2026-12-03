<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase A2, additive (brief §15, §16, §20).
 *
 * - log_asset_handovers: one row per physical issue or return. An issue is
 *   written with the custody it starts; a return waits for a receiving
 *   officer, and only their confirmation ends the custody. The holder's
 *   acknowledgement (in the app, or a signed paper form recorded by an
 *   officer) is kept apart from the physical flow.
 * - log_asset_replacements: a temporary replacement linked to the asset it
 *   stands in for, the repair, and how it was resolved.
 * - log_resource_assignments.expected_return_on: when custody is due back.
 * - log_maintenance.warranty_claim_reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_asset_handovers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            // issue or return.
            $table->string('kind', 8);
            $table->uuid('log_resource_id');
            $table->uuid('assignment_id');
            // user, person, department or location: the side holding the asset.
            $table->string('holder_type', 12);
            $table->uuid('holder_id');
            // issued (issue); awaiting_receipt, received, cancelled (return).
            $table->string('status', 18);
            // custody, transfer or replacement, with that record's reference.
            $table->string('source', 12)->default('custody');
            $table->string('source_reference', 40)->nullable();
            $table->json('accessories')->nullable();
            $table->json('missing_accessories')->nullable();
            $table->string('condition', 16)->nullable();
            $table->text('faults')->nullable();
            $table->boolean('damaged')->default(false);
            $table->uuid('return_location_id')->nullable();
            $table->text('remarks')->nullable();
            // Issuing officer (issue) or receiving officer once received (return).
            $table->foreignUuid('officer_id')->nullable()->constrained('users');
            $table->timestampTz('officer_confirmed_at')->nullable();
            $table->timestampTz('holder_acknowledged_at')->nullable();
            // in_app, paper, or not_required (a department or location holds it).
            $table->string('holder_ack_method', 12)->nullable();
            $table->foreignUuid('holder_ack_recorded_by')->nullable()->constrained('users');
            $table->string('holder_ack_note', 500)->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'assignment_id', 'log_resource_assignments');
            TenantSchema::foreign($table, 'return_location_id', 'log_locations');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'holder_type', 'holder_id']);
            $table->index(['organization_id', 'log_resource_id', 'created_at']);
        });

        Schema::create('log_asset_replacements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->uuid('original_resource_id');
            $table->uuid('replacement_resource_id');
            $table->string('holder_type', 8);
            $table->uuid('holder_id');
            $table->text('reason');
            $table->uuid('maintenance_id')->nullable();
            $table->uuid('replacement_assignment_id');
            $table->date('issued_on');
            $table->date('expected_return_on');
            // open, resolved.
            $table->string('status', 10)->default('open');
            // replacement_returned, made_permanent, other.
            $table->string('resolution', 24)->nullable();
            $table->text('resolution_note')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users');
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'original_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'replacement_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'maintenance_id', 'log_maintenance');
            TenantSchema::foreign($table, 'replacement_assignment_id', 'log_resource_assignments');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'status', 'expected_return_on']);
        });

        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->date('expected_return_on')->nullable();
        });
        Schema::table('log_maintenance', function (Blueprint $table) {
            $table->string('warranty_claim_reference', 80)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE log_asset_handovers ADD CONSTRAINT log_asset_handovers_kind_check CHECK (kind IN ('issue', 'return'))");
            DB::statement("ALTER TABLE log_asset_handovers ADD CONSTRAINT log_asset_handovers_status_check CHECK ((kind = 'issue' AND status = 'issued') OR (kind = 'return' AND status IN ('awaiting_receipt', 'received', 'cancelled')))");
            // One return in progress per custody.
            DB::statement("CREATE UNIQUE INDEX log_asset_handovers_one_open_return ON log_asset_handovers (assignment_id) WHERE status = 'awaiting_receipt'");
            DB::statement('ALTER TABLE log_asset_replacements ADD CONSTRAINT log_asset_replacements_distinct_check CHECK (original_resource_id <> replacement_resource_id)');
            DB::statement("ALTER TABLE log_asset_replacements ADD CONSTRAINT log_asset_replacements_status_check CHECK (status IN ('open', 'resolved') AND (status = 'open') = (resolution IS NULL))");
        }
    }

    public function down(): void
    {
        Schema::table('log_maintenance', function (Blueprint $table) {
            $table->dropColumn('warranty_claim_reference');
        });
        Schema::table('log_resource_assignments', function (Blueprint $table) {
            $table->dropColumn('expected_return_on');
        });
        Schema::dropIfExists('log_asset_replacements');
        Schema::dropIfExists('log_asset_handovers');
    }
};
