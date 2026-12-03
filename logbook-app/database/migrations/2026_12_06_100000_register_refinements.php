<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase C1, additive (brief §7, §10).
 *
 * - Procurement references: invoice and lease/rental (purchase_reference
 *   is the purchase order).
 * - Duplicate serial numbers are flagged for review, never refused: when
 *   flagged, who reviewed it and what they found.
 * - Lost: reported with a note, cleared when found. The RFP's statuses are
 *   derived (AssetStatus), so lost is the only new stored fact.
 * - last_verified_at: set by physical verification.
 * - Condition "damaged" (the RFP's six conditions; "unusable" is shown as
 *   Unserviceable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_resources', function (Blueprint $table) {
            $table->string('invoice_reference', 80)->nullable();
            $table->string('lease_reference', 80)->nullable();
            $table->timestampTz('serial_flagged_at')->nullable();
            $table->uuid('serial_reviewed_by')->nullable();
            $table->timestampTz('serial_reviewed_at')->nullable();
            $table->string('serial_review_note', 500)->nullable();
            $table->timestampTz('lost_at')->nullable();
            $table->uuid('lost_reported_by')->nullable();
            $table->string('lost_note', 500)->nullable();
            $table->timestampTz('last_verified_at')->nullable();
            $table->index(['organization_id', 'serial_number']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_condition_check;
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_condition_check
                    CHECK (condition IS NULL OR condition IN ('new', 'good', 'fair', 'poor', 'damaged', 'unusable'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                UPDATE log_resources SET condition = 'poor' WHERE condition = 'damaged';
                ALTER TABLE log_resources DROP CONSTRAINT log_resources_condition_check;
                ALTER TABLE log_resources ADD CONSTRAINT log_resources_condition_check
                    CHECK (condition IS NULL OR condition IN ('new', 'good', 'fair', 'poor', 'unusable'));
                SQL);
        }
        Schema::table('log_resources', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'serial_number']);
            $table->dropColumn([
                'invoice_reference', 'lease_reference', 'serial_flagged_at', 'serial_reviewed_by', 'serial_reviewed_at',
                'serial_review_note', 'lost_at', 'lost_reported_by', 'lost_note', 'last_verified_at',
            ]);
        });
    }
};
