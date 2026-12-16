<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0036 phase 1, additive: one table of holds on assets, booking
 * policies, blocking maintenance periods, and driver licences.
 *
 * - log_asset_reservations: every hold on an asset, whatever made it
 *   (an internal request, a rental item, a vehicle trip, a manual hold).
 *   Periods are UTC and half-open: [starts_at, ends_at). "exclusive" holds
 *   (internal bookings, outbound hires) may not overlap one another while
 *   confirmed or active; on PostgreSQL an exclusion constraint guarantees
 *   it even when two managers book at the same moment. Trips and inbound
 *   hire windows are not exclusive: the availability service weighs them.
 *   Rows are never deleted: they end completed, cancelled or expired.
 * - log_booking_policies: per category, or per asset (which wins).
 * - log_maintenance: an optional planned period, and whether it blocks use.
 * - log_people: driving licence classes and expiry (D3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_asset_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32)->nullable();
            $table->uuid('log_resource_id');
            // request, rental, trip, manual.
            $table->string('source', 12);
            // The rental item, trip or request line it stands for.
            $table->uuid('source_id')->nullable();
            // tentative, confirmed, active, completed, cancelled, expired.
            $table->string('status', 12);
            $table->boolean('exclusive')->default(true);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // A tentative hold blocks only until then.
            $table->timestampTz('hold_until')->nullable();
            $table->foreignUuid('for_user_id')->nullable()->constrained('users');
            $table->uuid('for_person_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->string('project', 120)->nullable();
            $table->string('purpose', 500)->nullable();
            $table->foreignUuid('responsible_id')->nullable()->constrained('users');
            $table->foreignUuid('operator_id')->nullable()->constrained('users');
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users');
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            $table->unique(['organization_id', 'reference']);
            $table->unique(['organization_id', 'source', 'source_id']);
            $table->index(['organization_id', 'log_resource_id', 'status', 'starts_at']);
            $table->index(['organization_id', 'status', 'ends_at']);
        });

        Schema::create('log_booking_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // Exactly one of the two: a category's rule, or one asset's override.
            $table->uuid('category_id')->nullable();
            $table->uuid('log_resource_id')->nullable();
            // not_bookable, permanent, shared, temporary, internal, external, both, restricted.
            $table->string('usage', 12)->default('not_bookable');
            $table->boolean('approval_required')->default(true);
            $table->json('department_ids')->nullable();
            $table->json('roles')->nullable();
            $table->unsignedInteger('min_minutes')->nullable();
            $table->unsignedInteger('max_minutes')->nullable();
            $table->unsignedInteger('advance_days')->nullable();
            $table->uuid('checkout_sheet_id')->nullable();
            $table->uuid('return_sheet_id')->nullable();
            $table->json('accessories')->nullable();
            $table->string('licence_class', 16)->nullable();
            $table->boolean('extensions_allowed')->default(true);
            $table->boolean('temporary_custody')->default(false);
            $table->foreignUuid('manager_id')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'category_id', 'log_resource_categories');
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            $table->unique(['organization_id', 'category_id']);
            $table->unique(['organization_id', 'log_resource_id']);
        });

        Schema::table('log_maintenance', function (Blueprint $table) {
            $table->timestampTz('planned_from')->nullable();
            $table->timestampTz('planned_to')->nullable();
            $table->boolean('blocks_use')->default(false);
        });

        Schema::table('log_people', function (Blueprint $table) {
            $table->json('licence_classes')->nullable();
            $table->date('licence_expires_on')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_asset_reservations ADD CONSTRAINT log_asset_reservations_period_check CHECK (ends_at > starts_at);
                ALTER TABLE log_asset_reservations ADD CONSTRAINT log_asset_reservations_source_check CHECK (source IN ('request', 'rental', 'trip', 'manual'));
                ALTER TABLE log_asset_reservations ADD CONSTRAINT log_asset_reservations_status_check
                    CHECK (status IN ('tentative', 'confirmed', 'active', 'completed', 'cancelled', 'expired'));
                ALTER TABLE log_asset_reservations ADD CONSTRAINT log_asset_reservations_hold_check CHECK (status <> 'tentative' OR hold_until IS NOT NULL);
                ALTER TABLE log_booking_policies ADD CONSTRAINT log_booking_policies_owner_check CHECK (num_nonnulls(category_id, log_resource_id) = 1);
                ALTER TABLE log_booking_policies ADD CONSTRAINT log_booking_policies_usage_check
                    CHECK (usage IN ('not_bookable', 'permanent', 'shared', 'temporary', 'internal', 'external', 'both', 'restricted'));
                ALTER TABLE log_maintenance ADD CONSTRAINT log_maintenance_planned_check CHECK (planned_to IS NULL OR planned_from IS NULL OR planned_to > planned_from);
                SQL);
            // The final guard against two exclusive holds overlapping, even when
            // booked concurrently. btree_gist is a trusted extension (PG 13+):
            // the database owner may create it. Without it the service's row
            // locks still serialise bookings.
            $available = DB::selectOne("select exists(select 1 from pg_extension where extname = 'btree_gist') as installed,
                exists(select 1 from pg_available_extensions where name = 'btree_gist') as available,
                has_database_privilege(current_database(), 'CREATE') as can_create");
            if ($available->installed || ($available->available && $available->can_create)) {
                DB::unprepared(<<<'SQL'
                    CREATE EXTENSION IF NOT EXISTS btree_gist;
                    ALTER TABLE log_asset_reservations ADD CONSTRAINT log_asset_reservations_no_overlap
                        EXCLUDE USING gist (organization_id WITH =, log_resource_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
                        WHERE (exclusive AND status IN ('confirmed', 'active'));
                    SQL);
            }
        }
    }

    public function down(): void
    {
        Schema::table('log_people', function (Blueprint $table) {
            $table->dropColumn(['licence_classes', 'licence_expires_on']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE log_maintenance DROP CONSTRAINT IF EXISTS log_maintenance_planned_check');
        }
        Schema::table('log_maintenance', function (Blueprint $table) {
            $table->dropColumn(['planned_from', 'planned_to', 'blocks_use']);
        });
        Schema::dropIfExists('log_booking_policies');
        Schema::dropIfExists('log_asset_reservations');
    }
};
