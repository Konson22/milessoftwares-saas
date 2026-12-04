<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 of docs/audits/petrol-system-audit-2026-12-04.md. Additive except
 * for stations.inventory_mode, which nothing ever read (finding F8).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Exceptions: one register for shift and station differences.
        Schema::table('shift_exceptions', function (Blueprint $table) {
            $table->uuid('shift_id')->nullable()->change();
            $table->bigInteger('expected_value')->nullable();
            $table->bigInteger('actual_value')->nullable();
            $table->bigInteger('difference_value')->nullable();
            $table->string('unit', 8)->nullable();
            $table->uuid('attendant_id')->nullable();
            $table->uuid('nozzle_id')->nullable();
            $table->uuid('tank_id')->nullable();
            $table->json('evidence')->nullable();
            $table->string('dedupe_key', 160)->nullable();
            $table->timestamp('detected_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unique(['organization_id', 'dedupe_key']);
            $table->index(['branch_id', 'status']);
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->string('reconciliation_status', 16)->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->json('cash_by_currency')->nullable();
        });

        Schema::table('stations', function (Blueprint $table) {
            $table->json('tolerances')->nullable();
            $table->dropColumn('inventory_mode');
        });

        Schema::table('meter_readings', function (Blueprint $table) {
            $table->unsignedBigInteger('original_milli')->nullable();
            $table->uuid('corrected_by')->nullable();
            $table->timestamp('corrected_at')->nullable();
            $table->index(['nozzle_id', 'recorded_at']);
        });

        Schema::table('tank_measurements', function (Blueprint $table) {
            $table->bigInteger('adjustment_milli')->nullable();
            $table->string('adjustment_reason')->nullable();
            // How many dip adjustments the tank had when this dip was taken:
            // a later adjustment makes this dip stale.
            $table->unsignedInteger('count_position')->nullable();
        });

        Schema::table('fuel_receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('ordered_milli')->nullable();
            $table->unsignedBigInteger('received_milli')->nullable();
            // The book when unloading started, under the tank lock: what left
            // the tank during unloading is the book's movement since then.
            $table->bigInteger('book_before_milli')->nullable();
            $table->unsignedInteger('before_depth_mm')->nullable();
            $table->unsignedInteger('after_depth_mm')->nullable();
            $table->uuid('completed_by')->nullable();
            $table->string('override_reason')->nullable();
            $table->string('unmeasured_reason')->nullable();
            $table->string('delivery_note')->nullable();
            $table->string('approval_note')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->string('rejection_reason')->nullable();
        });

        Schema::table('fuel_sales', function (Blueprint $table) {
            $table->string('source', 16)->default('web');
            $table->timestamp('device_time')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('device_id', 64)->nullable();
            $table->boolean('clock_flag')->default(false);
            $table->uuid('price_id')->nullable();
        });

        Schema::create('sale_reversals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->foreignUuid('fuel_sale_id')->constrained();
            $table->uuid('shift_id');
            $table->string('type', 24);
            $table->string('reason');
            $table->boolean('restores_stock');
            $table->string('status', 16);
            $table->uuid('requested_by');
            $table->timestamp('requested_at');
            $table->uuid('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
            $table->index(['shift_id', 'status']);
        });
        // One live reversal per sale: a second request waits for the first.
        DB::statement("create unique index sale_reversals_one_live on sale_reversals (fuel_sale_id) where status in ('pending', 'approved')");

        Schema::table('expenses', function (Blueprint $table) {
            $table->uuid('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->uuid('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->index(['shift_id', 'approval_status']);
        });

        Schema::create('offline_rejections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->uuid('user_id');
            $table->uuid('submission_id');
            $table->string('kind', 32);
            $table->json('payload');
            $table->string('error');
            $table->unsignedInteger('attempts')->default(1);
            $table->string('device_id', 64)->nullable();
            $table->timestamp('device_time')->nullable();
            $table->timestamp('received_at');
            $table->string('status', 16);
            $table->uuid('dismissed_by')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->string('dismiss_reason')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution')->nullable();
            $table->uuid('exception_id')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'submission_id']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('branch_id');
            $table->uuid('user_id');
            $table->string('device_id', 64);
            $table->string('app_version', 32)->nullable();
            $table->unsignedInteger('pending_count')->default(0);
            $table->unsignedInteger('refused_count')->default(0);
            $table->integer('clock_skew_seconds')->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->unique(['organization_id', 'branch_id', 'user_id', 'device_id']);
        });

        // Indexes the custody and meter queries lean on (finding F18).
        Schema::table('cash_transfers', function (Blueprint $table) {
            $table->index(['shift_id', 'source_type', 'source_id', 'status']);
            $table->index(['source_type', 'source_id', 'status']);
            $table->index(['destination_type', 'destination_id', 'status']);
        });
        Schema::table('bank_deposits', function (Blueprint $table) {
            $table->index(['safe_id', 'status']);
        });

        // The audit trail cannot be rewritten (finding F16). PostgreSQL only:
        // the test database is SQLite, where the model guard applies.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                create or replace function petrol_audit_logs_append_only() returns trigger as $$
                begin
                    raise exception 'audit_logs is append-only';
                end;
                $$ language plpgsql;
                drop trigger if exists audit_logs_append_only on audit_logs;
                create trigger audit_logs_append_only before update or delete on audit_logs
                    for each row execute function petrol_audit_logs_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('drop trigger if exists audit_logs_append_only on audit_logs; drop function if exists petrol_audit_logs_append_only();');
        }

        Schema::table('bank_deposits', function (Blueprint $table) {
            $table->dropIndex(['safe_id', 'status']);
        });
        Schema::table('cash_transfers', function (Blueprint $table) {
            $table->dropIndex(['shift_id', 'source_type', 'source_id', 'status']);
            $table->dropIndex(['source_type', 'source_id', 'status']);
            $table->dropIndex(['destination_type', 'destination_id', 'status']);
        });
        Schema::dropIfExists('devices');
        Schema::dropIfExists('offline_rejections');
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['shift_id', 'approval_status']);
            $table->dropColumn(['approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'decision_note']);
        });
        DB::statement('drop index if exists sale_reversals_one_live');
        Schema::dropIfExists('sale_reversals');
        Schema::table('fuel_sales', function (Blueprint $table) {
            $table->dropColumn(['source', 'device_time', 'received_at', 'device_id', 'clock_flag', 'price_id']);
        });
        Schema::table('fuel_receipts', function (Blueprint $table) {
            $table->dropColumn([
                'ordered_milli', 'received_milli', 'book_before_milli', 'before_depth_mm', 'after_depth_mm', 'completed_by',
                'override_reason', 'unmeasured_reason', 'delivery_note', 'approval_note', 'rejected_by', 'rejection_reason',
            ]);
        });
        Schema::table('tank_measurements', function (Blueprint $table) {
            $table->dropColumn(['adjustment_milli', 'adjustment_reason', 'count_position']);
        });
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->dropIndex(['nozzle_id', 'recorded_at']);
            $table->dropColumn(['original_milli', 'corrected_by', 'corrected_at']);
        });
        Schema::table('stations', function (Blueprint $table) {
            $table->dropColumn('tolerances');
            $table->string('inventory_mode', 16)->default('sales');
        });
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn(['reconciliation_status', 'reconciled_at', 'cash_by_currency']);
        });
        Schema::table('shift_exceptions', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'dedupe_key']);
            $table->dropIndex(['branch_id', 'status']);
            $table->dropColumn([
                'expected_value', 'actual_value', 'difference_value', 'unit', 'attendant_id', 'nozzle_id', 'tank_id',
                'evidence', 'dedupe_key', 'detected_at', 'approved_by', 'approved_at',
            ]);
        });
    }
};
