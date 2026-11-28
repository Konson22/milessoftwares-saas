<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0034 phase 3, lifecycle and accountability. All additive:
 *
 * - Transfers: a request to move an asset to another custodian and/or
 *   location, approved by someone else and completed only when the
 *   receiving side confirms; completion moves custody and location in the
 *   same transaction (decision 4).
 * - QR tokens: an opaque random token per asset (decision 8). It names
 *   nothing; scanning resolves it after sign-in, inside the workspace.
 * - Verification counts: a session of expected assets, each found,
 *   missing, damaged or elsewhere, reconciled when it is closed.
 * - Documents: asset documents gain a type, a reference, issue and expiry
 *   dates; expiry reminders go through log_reminders.
 * - Disposal: requested, approved by someone else, completed; only a
 *   completed disposal makes an asset "disposed".
 * - Expenses: what an asset cost besides its purchase, fuel and
 *   maintenance (insurance, licences, tyres…), each in its own currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_resources', function (Blueprint $table) {
            $table->string('qr_token', 40)->nullable();
            $table->unique('qr_token');
        });

        Schema::create('log_asset_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->uuid('resource_id');
            // The custodian and location when it was asked, as text (history).
            $table->string('from_holder', 200)->nullable();
            $table->uuid('from_location_id')->nullable();
            // user, person, department, location; or none (location only).
            $table->string('to_type', 16)->nullable();
            $table->uuid('to_id')->nullable();
            $table->uuid('to_location_id')->nullable();
            $table->text('reason');
            $table->date('planned_on')->nullable();
            $table->string('status', 16)->default('requested');
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users');
            $table->timestampTz('received_at')->nullable();
            $table->string('received_condition', 16)->nullable();
            $table->text('received_note')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            TenantSchema::foreign($table, 'from_location_id', 'log_locations');
            TenantSchema::foreign($table, 'to_location_id', 'log_locations');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'resource_id', 'status']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('log_verifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->string('title', 160);
            $table->uuid('location_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->uuid('category_id')->nullable();
            $table->string('status', 16)->default('open');
            $table->text('notes')->nullable();
            $table->foreignUuid('started_by')->constrained('users');
            $table->foreignUuid('closed_by')->nullable()->constrained('users');
            $table->timestampTz('closed_at')->nullable();
            // The reconciliation when closed: counts per result.
            $table->json('summary')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'location_id', 'log_locations');
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
            $table->unique(['organization_id', 'reference']);
        });

        Schema::create('log_verification_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('verification_id');
            $table->uuid('resource_id');
            // In the session's scope when it started (false: found there unexpectedly).
            $table->boolean('expected')->default(true);
            // null (not checked), found, missing, damaged, elsewhere.
            $table->string('result', 16)->nullable();
            $table->string('condition', 16)->nullable();
            $table->uuid('seen_location_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignUuid('checked_by')->nullable()->constrained('users');
            $table->timestampTz('checked_at')->nullable();
            $table->uuid('exception_id')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'verification_id', 'log_verifications');
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            TenantSchema::foreign($table, 'seen_location_id', 'log_locations');
            TenantSchema::foreign($table, 'exception_id', 'log_exceptions');
            $table->unique(['organization_id', 'verification_id', 'resource_id']);
        });

        Schema::table('log_work_files', function (Blueprint $table) {
            $table->string('doc_type', 32)->nullable();
            $table->string('doc_reference', 80)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->index(['organization_id', 'expires_on']);
        });

        Schema::create('log_asset_disposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            $table->uuid('resource_id');
            // sold, scrapped, donated, transferred_out, lost, written_off.
            $table->string('method', 24);
            $table->text('reason');
            $table->date('proposed_on')->nullable();
            $table->string('status', 16)->default('requested');
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users');
            $table->timestampTz('completed_at')->nullable();
            $table->date('disposed_on')->nullable();
            // Buyer, recipient or the authority that wrote it off.
            $table->string('recipient', 200)->nullable();
            $table->decimal('value', 14, 2)->nullable();
            $table->char('value_currency', 3)->nullable();
            $table->text('completion_note')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'resource_id', 'status']);
        });

        Schema::create('log_asset_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('resource_id');
            $table->date('spent_on');
            $table->string('category', 24);
            $table->string('description', 300);
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3);
            $table->string('supplier', 160)->nullable();
            $table->string('reference', 80)->nullable();
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'resource_id', 'log_resources');
            $table->index(['organization_id', 'resource_id', 'spent_on']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_asset_transfers ADD CONSTRAINT log_asset_transfers_status_check
                    CHECK (status IN ('requested', 'approved', 'completed', 'rejected', 'cancelled'));
                ALTER TABLE log_asset_transfers ADD CONSTRAINT log_asset_transfers_target_check
                    CHECK ((to_type IS NULL AND to_id IS NULL AND to_location_id IS NOT NULL)
                        OR (to_type IN ('user', 'person', 'department', 'location') AND to_id IS NOT NULL));
                ALTER TABLE log_verifications ADD CONSTRAINT log_verifications_status_check CHECK (status IN ('open', 'closed'));
                ALTER TABLE log_verification_items ADD CONSTRAINT log_verification_items_result_check
                    CHECK (result IS NULL OR result IN ('found', 'missing', 'damaged', 'elsewhere'));
                ALTER TABLE log_asset_disposals ADD CONSTRAINT log_asset_disposals_status_check
                    CHECK (status IN ('requested', 'approved', 'completed', 'rejected', 'cancelled'));
                ALTER TABLE log_asset_disposals ADD CONSTRAINT log_asset_disposals_method_check
                    CHECK (method IN ('sold', 'scrapped', 'donated', 'transferred_out', 'lost', 'written_off'));
                ALTER TABLE log_asset_disposals ADD CONSTRAINT log_asset_disposals_value_check CHECK (value IS NULL OR (value >= 0 AND value_currency IS NOT NULL));
                ALTER TABLE log_asset_expenses ADD CONSTRAINT log_asset_expenses_amount_check CHECK (amount >= 0);
                CREATE UNIQUE INDEX log_asset_disposals_one_open ON log_asset_disposals (organization_id, resource_id)
                    WHERE status IN ('requested', 'approved');
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_asset_expenses');
        Schema::dropIfExists('log_asset_disposals');
        Schema::table('log_work_files', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'expires_on']);
            $table->dropColumn(['doc_type', 'doc_reference', 'issued_on', 'expires_on']);
        });
        Schema::dropIfExists('log_verification_items');
        Schema::dropIfExists('log_verifications');
        Schema::dropIfExists('log_asset_transfers');
        Schema::table('log_resources', function (Blueprint $table) {
            $table->dropUnique(['qr_token']);
            $table->dropColumn('qr_token');
        });
    }
};
