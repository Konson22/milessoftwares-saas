<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase B2, additive (brief §18): Requested → Approved →
 * Dispatched (in transit) → Received, with Disputed for damaged, missing or
 * rejected deliveries, and consignments grouping several assets dispatched
 * together (receipt stays per asset, so partial receipt is tracked).
 *
 * - log_transfer_consignments: one dispatch: who sent it, who carries it
 *   (custody during transit), expected arrival, and a status that follows
 *   its transfers (in_transit, partially_received, disputed, received).
 * - log_asset_transfers: dispatch fields, receipt outcome (received,
 *   damaged, missing, rejected) and dispute resolution.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_transfer_consignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->foreignUuid('dispatched_by')->constrained('users');
            $table->timestampTz('dispatched_at');
            $table->date('expected_arrival_on')->nullable();
            // Who carries it: the custody responsibility while in transit.
            $table->string('carrier', 200);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('in_transit');
            $table->timestamps();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'status']);
        });

        Schema::table('log_asset_transfers', function (Blueprint $table) {
            $table->uuid('consignment_id')->nullable();
            $table->foreignUuid('dispatched_by')->nullable()->constrained('users');
            $table->timestampTz('dispatched_at')->nullable();
            $table->string('dispatch_condition', 16)->nullable();
            // received, damaged, missing, rejected.
            $table->string('receipt_outcome', 10)->nullable();
            // accepted_damaged, received_late, returned_to_source, lost.
            $table->string('resolution', 20)->nullable();
            $table->text('resolution_note')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users');
            $table->timestampTz('resolved_at')->nullable();
            TenantSchema::foreign($table, 'consignment_id', 'log_transfer_consignments');
            $table->index(['organization_id', 'consignment_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_asset_transfers DROP CONSTRAINT log_asset_transfers_status_check;
                ALTER TABLE log_asset_transfers ADD CONSTRAINT log_asset_transfers_status_check
                    CHECK (status IN ('requested', 'approved', 'in_transit', 'disputed', 'completed', 'returned', 'lost', 'rejected', 'cancelled'));
                ALTER TABLE log_asset_transfers ADD CONSTRAINT log_asset_transfers_outcome_check
                    CHECK (receipt_outcome IS NULL OR receipt_outcome IN ('received', 'damaged', 'missing', 'rejected'));
                ALTER TABLE log_transfer_consignments ADD CONSTRAINT log_transfer_consignments_status_check
                    CHECK (status IN ('in_transit', 'partially_received', 'disputed', 'received'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_asset_transfers DROP CONSTRAINT log_asset_transfers_outcome_check;
                ALTER TABLE log_asset_transfers DROP CONSTRAINT log_asset_transfers_status_check;
                ALTER TABLE log_asset_transfers ADD CONSTRAINT log_asset_transfers_status_check
                    CHECK (status IN ('requested', 'approved', 'completed', 'rejected', 'cancelled'));
                SQL);
        }
        Schema::table('log_asset_transfers', function (Blueprint $table) {
            $table->dropForeign('log_asset_transfers_consignment_id_tenant_fk');
            $table->dropIndex(['organization_id', 'consignment_id']);
            $table->dropConstrainedForeignId('dispatched_by');
            $table->dropConstrainedForeignId('resolved_by');
            $table->dropColumn(['consignment_id', 'dispatched_at', 'dispatch_condition', 'receipt_outcome', 'resolution', 'resolution_note', 'resolved_at']);
        });
        Schema::dropIfExists('log_transfer_consignments');
    }
};
