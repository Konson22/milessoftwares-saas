<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase C3, additive (brief §21): verification campaigns.
 *
 * - log_verifications: due date, assigned officers, and a custodian scope.
 * - log_verification_items: what was expected when the campaign started
 *   (location, custodian, condition), what was seen (custodian), scan
 *   counts for duplicate scans, and the resolution of a discrepancy:
 *   pending until someone other than the verifier approves or rejects the
 *   correction. Closing a campaign never changes official records itself.
 * - Results add wrong custodian, condition mismatch and unable to verify.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_verifications', function (Blueprint $table) {
            $table->date('due_on')->nullable();
            $table->json('officer_ids')->nullable();
            $table->string('holder_type', 8)->nullable();
            $table->uuid('holder_id')->nullable();
        });

        Schema::table('log_verification_items', function (Blueprint $table) {
            // "condition_mismatch" is 18 characters.
            $table->string('result', 20)->nullable()->change();
            $table->uuid('expected_location_id')->nullable();
            $table->string('expected_location', 300)->nullable();
            $table->string('expected_holder', 200)->nullable();
            $table->string('expected_condition', 16)->nullable();
            $table->string('seen_holder', 200)->nullable();
            $table->unsignedInteger('scan_count')->default(0);
            $table->timestampTz('last_scanned_at')->nullable();
            // pending, approved, rejected: only for discrepancies.
            $table->string('resolution', 10)->nullable();
            $table->text('resolution_note')->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users');
            $table->timestampTz('resolved_at')->nullable();
            TenantSchema::foreign($table, 'expected_location_id', 'log_locations');
            $table->index(['organization_id', 'resolution']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_verification_items DROP CONSTRAINT log_verification_items_result_check;
                ALTER TABLE log_verification_items ADD CONSTRAINT log_verification_items_result_check
                    CHECK (result IS NULL OR result IN ('found', 'missing', 'damaged', 'elsewhere', 'wrong_custodian', 'condition_mismatch', 'unable'));
                ALTER TABLE log_verification_items ADD CONSTRAINT log_verification_items_resolution_check
                    CHECK (resolution IS NULL OR resolution IN ('pending', 'approved', 'rejected'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_verification_items DROP CONSTRAINT log_verification_items_resolution_check;
                UPDATE log_verification_items SET result = 'found' WHERE result IN ('wrong_custodian', 'unable');
                UPDATE log_verification_items SET result = 'damaged' WHERE result = 'condition_mismatch';
                ALTER TABLE log_verification_items DROP CONSTRAINT log_verification_items_result_check;
                ALTER TABLE log_verification_items ADD CONSTRAINT log_verification_items_result_check
                    CHECK (result IS NULL OR result IN ('found', 'missing', 'damaged', 'elsewhere'));
                SQL);
        }
        Schema::table('log_verification_items', function (Blueprint $table) {
            $table->dropForeign('log_verification_items_expected_location_id_tenant_fk');
            $table->dropIndex(['organization_id', 'resolution']);
            $table->dropConstrainedForeignId('resolved_by');
            $table->string('result', 16)->nullable()->change();
            $table->dropColumn([
                'expected_location_id', 'expected_location', 'expected_holder', 'expected_condition', 'seen_holder',
                'scan_count', 'last_scanned_at', 'resolution', 'resolution_note', 'resolved_at',
            ]);
        });
        Schema::table('log_verifications', function (Blueprint $table) {
            $table->dropColumn(['due_on', 'officer_ids', 'holder_type', 'holder_id']);
        });
    }
};
