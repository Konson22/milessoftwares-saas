<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0036 phase 3, additive: the shared release and return of an asset.
 *
 * log_asset_checkouts: one row per release of an asset against a hold
 * (log_asset_reservations). It goes pending → out (the receiver
 * confirms; custody moves only then) → returned, or lost; a pending
 * release the receiver declines is cancelled. It keeps the opening and
 * closing condition, readings, accessories, inspection entries, the
 * return outcome, the issue raised from the return, and when overdue
 * notices and escalation went out. At most one open (pending or out)
 * check-out per asset, enforced by a partial unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_asset_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->uuid('log_resource_id');
            $table->uuid('reservation_id');
            $table->uuid('request_id')->nullable();
            $table->uuid('allocation_id')->nullable();
            $table->string('status', 12)->default('pending');
            // Who takes it, who released it, and when the receiver confirmed.
            $table->foreignUuid('holder_id')->constrained('users');
            $table->foreignUuid('released_by')->constrained('users');
            $table->timestampTz('released_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->text('decline_reason')->nullable();
            $table->timestampTz('due_at');
            // Readings (odometer or hour meter) and condition, out and back.
            $table->string('reading_measure', 12)->nullable();
            $table->decimal('opening_reading', 14, 2)->nullable();
            $table->decimal('closing_reading', 14, 2)->nullable();
            $table->string('opening_condition', 20);
            $table->string('return_condition', 20)->nullable();
            // [{name, present}] as checked out and as returned.
            $table->json('accessories_out')->nullable();
            $table->json('accessories_back')->nullable();
            $table->uuid('checkout_entry_id')->nullable();
            $table->uuid('return_entry_id')->nullable();
            $table->text('release_note')->nullable();
            // The return.
            $table->timestampTz('returned_at')->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users');
            $table->string('outcome', 20)->nullable();
            $table->text('return_note')->nullable();
            $table->uuid('issue_id')->nullable();
            // Usage assignment made for the period (assigned-only sheets), ended on return.
            $table->uuid('assignment_id')->nullable();
            // Overdue handling: notices sent, not states.
            $table->timestampTz('overdue_notified_at')->nullable();
            $table->timestampTz('escalated_at')->nullable();
            // Idempotency keys for retried submissions (phone, double clicks).
            $table->string('release_key', 64)->nullable();
            $table->string('return_key', 64)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            TenantSchema::foreign($table, 'reservation_id', 'log_asset_reservations');
            $table->unique(['organization_id', 'reference']);
            $table->unique(['organization_id', 'release_key']);
            $table->unique(['organization_id', 'return_key']);
            $table->index(['organization_id', 'status', 'due_at']);
            $table->index(['organization_id', 'log_resource_id', 'released_at']);
            $table->index(['organization_id', 'holder_id']);
        });
        // One open check-out per asset (both drivers support partial indexes).
        DB::statement("CREATE UNIQUE INDEX log_asset_checkouts_one_open ON log_asset_checkouts (organization_id, log_resource_id) WHERE status IN ('pending', 'out')");

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_asset_checkouts ADD CONSTRAINT log_asset_checkouts_status_check CHECK (status IN ('pending', 'out', 'returned', 'lost', 'cancelled'));
                ALTER TABLE log_asset_checkouts ADD CONSTRAINT log_asset_checkouts_outcome_check
                    CHECK (outcome IS NULL OR outcome IN ('good', 'needs_cleaning', 'needs_attention', 'damaged', 'incomplete', 'lost'));
                ALTER TABLE log_asset_checkouts ADD CONSTRAINT log_asset_checkouts_measure_check CHECK (reading_measure IS NULL OR reading_measure IN ('odometer', 'hour_meter'));
                ALTER TABLE log_asset_checkouts ADD CONSTRAINT log_asset_checkouts_readings_check CHECK (opening_reading IS NULL OR opening_reading >= 0);
                ALTER TABLE log_asset_checkouts ADD CONSTRAINT log_asset_checkouts_return_check CHECK ((status IN ('returned', 'lost')) = (outcome IS NOT NULL));
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_asset_checkouts');
    }
};
