<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0036 phase 2, additive: internal asset requests and what is given
 * for them.
 *
 * - log_asset_requests: who asks, for what, when, why; its own status
 *   (draft → submitted → under review → approved → allocated → closed,
 *   with needs_info, rejected, cancelled, partially_allocated). Approval
 *   never changes custody.
 * - log_asset_request_lines: a specific asset, or a category and how many.
 * - log_asset_allocations: each asset given for a line, with its hold
 *   (log_asset_reservations, source "request", source_id = allocation).
 *   Rows stay when an asset is replaced or taken back: that is the
 *   allocation history.
 * - log_reservation_extensions: asked-for new returns; the hold moves only
 *   when one is approved, and the previous end stays here.
 * - log_asset_reservations.handover: whether the hold needs a physical
 *   check-out (phase 3); holds that do not (a meeting room) complete by
 *   themselves at their end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_asset_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->foreignUuid('requested_by')->constrained('users');
            $table->uuid('department_id')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('purpose', 500);
            $table->string('project', 120)->nullable();
            $table->string('destination', 200)->nullable();
            $table->uuid('location_id')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('priority', 8)->default('normal');
            $table->text('requirements')->nullable();
            $table->boolean('operator_needed')->default(false);
            $table->foreignUuid('approver_id')->nullable()->constrained('users');
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->text('info_requested')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'location_id', 'log_locations');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'status', 'starts_at']);
            $table->index(['organization_id', 'requested_by']);
        });

        Schema::create('log_asset_request_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('request_id');
            // A specific asset, or a category and how many.
            $table->uuid('log_resource_id')->nullable();
            $table->uuid('category_id')->nullable();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('note', 500)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'request_id', 'log_asset_requests');
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
        });

        Schema::create('log_asset_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('request_id');
            $table->uuid('line_id');
            $table->uuid('log_resource_id');
            $table->uuid('reservation_id')->nullable();
            // active, replaced, cancelled.
            $table->string('status', 10)->default('active');
            $table->foreignUuid('operator_id')->nullable()->constrained('users');
            $table->uuid('replaces_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignUuid('allocated_by')->constrained('users');
            $table->foreignUuid('ended_by')->nullable()->constrained('users');
            $table->timestampTz('ended_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'request_id', 'log_asset_requests');
            TenantSchema::foreign($table, 'line_id', 'log_asset_request_lines');
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'reservation_id', 'log_asset_reservations');
            $table->index(['organization_id', 'request_id', 'status']);
        });

        Schema::create('log_reservation_extensions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('reservation_id');
            $table->uuid('request_id')->nullable();
            $table->timestampTz('previous_ends_at');
            $table->timestampTz('requested_ends_at');
            $table->text('reason');
            // pending, approved, rejected, withdrawn.
            $table->string('status', 10)->default('pending');
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'reservation_id', 'log_asset_reservations');
            TenantSchema::foreign($table, 'request_id', 'log_asset_requests');
            $table->index(['organization_id', 'status']);
        });

        Schema::table('log_asset_reservations', function (Blueprint $table) {
            $table->boolean('handover')->default(false);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_asset_requests ADD CONSTRAINT log_asset_requests_status_check
                    CHECK (status IN ('draft', 'submitted', 'under_review', 'needs_info', 'approved', 'partially_allocated', 'allocated', 'rejected', 'cancelled', 'closed'));
                ALTER TABLE log_asset_requests ADD CONSTRAINT log_asset_requests_period_check CHECK (ends_at > starts_at);
                ALTER TABLE log_asset_requests ADD CONSTRAINT log_asset_requests_priority_check CHECK (priority IN ('low', 'normal', 'high', 'urgent'));
                ALTER TABLE log_asset_request_lines ADD CONSTRAINT log_asset_request_lines_what_check CHECK (num_nonnulls(log_resource_id, category_id) = 1);
                ALTER TABLE log_asset_request_lines ADD CONSTRAINT log_asset_request_lines_quantity_check CHECK (quantity BETWEEN 1 AND 50 AND (log_resource_id IS NULL OR quantity = 1));
                ALTER TABLE log_asset_allocations ADD CONSTRAINT log_asset_allocations_status_check CHECK (status IN ('active', 'replaced', 'cancelled'));
                ALTER TABLE log_reservation_extensions ADD CONSTRAINT log_reservation_extensions_status_check CHECK (status IN ('pending', 'approved', 'rejected', 'withdrawn'));
                ALTER TABLE log_reservation_extensions ADD CONSTRAINT log_reservation_extensions_later_check CHECK (requested_ends_at <> previous_ends_at);
                SQL);
        }
    }

    public function down(): void
    {
        Schema::table('log_asset_reservations', function (Blueprint $table) {
            $table->dropColumn('handover');
        });
        Schema::dropIfExists('log_reservation_extensions');
        Schema::dropIfExists('log_asset_allocations');
        Schema::dropIfExists('log_asset_request_lines');
        Schema::dropIfExists('log_asset_requests');
    }
};
