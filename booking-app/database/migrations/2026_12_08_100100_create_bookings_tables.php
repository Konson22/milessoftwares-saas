<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0042: a booking is one request by one person for one period; its
 * lines say which resources (and how many units) it takes. Lines hold
 * their resource while the booking is approved or completed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_series', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->string('reference', 30);
            $table->foreignUuid('organizer_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            // daily | weekly | monthly
            $table->string('frequency', 10);
            $table->unsignedSmallInteger('interval')->default(1);
            $table->jsonb('weekdays')->nullable();
            $table->date('starts_on');
            $table->date('until')->nullable();
            $table->unsignedSmallInteger('max_occurrences')->nullable();
            $table->time('start_time');
            $table->time('end_time');
            // Days between the start date and the end date of an occurrence
            // (0: same day; a vehicle kept overnight: 1).
            $table->unsignedSmallInteger('span_days')->default(0);
            // What each occurrence books: [{resource_id, quantity}].
            $table->jsonb('lines');
            $table->jsonb('excluded_dates')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'reference']);
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id');
            $table->string('reference', 30);
            $table->foreignId('series_id')->nullable()->constrained('booking_series')->restrictOnDelete();
            $table->foreignUuid('organizer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->text('purpose')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // People taking part (checked against the seats of spaces).
            $table->unsignedInteger('participants')->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('is_confidential')->default(false);
            $table->string('status', 20)->default('pending')->index();
            // manual | automatic: how the booking was finally approved.
            $table->string('approval_method', 20)->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->boolean('is_series_exception')->default(false);
            $table->timestampsTz();

            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'starts_at']);
            $table->index(['organizer_id', 'starts_at']);
            $table->index(['department_id', 'starts_at']);
        });

        Schema::create('booking_lines', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resource_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            // Copies of the booking's period; blocked_until adds the
            // resource's buffer. Kept here so the constraint can see them.
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('blocked_until');
            // The resource's capacity mode, copied (it never changes).
            $table->boolean('exclusive');
            // Whether the line holds its resource: the booking is approved
            // or completed. Maintained by trigger from bookings.status.
            $table->boolean('holds')->default(false);
            // not_required | pending | approved | rejected
            $table->string('approval', 20)->default('not_required');
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
            $table->unique(['booking_id', 'resource_id']);
            $table->index(['resource_id', 'starts_at']);
        });

        Schema::create('booking_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 20)->nullable();
            $table->text('reason')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['booking_id', 'created_at']);
        });

        Schema::create('booking_reminders', function (Blueprint $table) {
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('minutes_before');
            $table->timestampTz('sent_at')->useCurrent();
            $table->primary(['booking_id', 'minutes_before']);
        });

        // Per-workspace, per-year reference numbers (App\Support\References).
        Schema::create('reference_counters', function (Blueprint $table) {
            $table->uuid('organization_id');
            $table->string('kind', 4);
            $table->smallInteger('year');
            $table->unsignedInteger('last');
            $table->primary(['organization_id', 'kind', 'year']);
        });

        DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_time_order CHECK (ends_at > starts_at)');
        DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_status_valid CHECK (status IN ('pending','approved','rejected','cancelled','completed','expired'))");
        DB::statement('ALTER TABLE booking_lines ADD CONSTRAINT booking_lines_time_order CHECK (ends_at > starts_at AND blocked_until >= ends_at)');
        DB::statement('ALTER TABLE booking_lines ADD CONSTRAINT booking_lines_quantity CHECK (quantity >= 1 AND (quantity = 1 OR NOT exclusive))');
        DB::statement("ALTER TABLE booking_lines ADD CONSTRAINT booking_lines_approval_valid CHECK (approval IN ('not_required','pending','approved','rejected'))");
        DB::statement('ALTER TABLE resource_blocks ADD CONSTRAINT resource_blocks_time_order CHECK (ends_at > starts_at)');

        // The database-level guarantee against double booking: two holding
        // lines of one exclusive resource never overlap (half-open ranges,
        // so 09:00-10:00 and 10:00-11:00 do not). Pooled resources cannot be
        // summed by a constraint: the application locks the resource row
        // and counts units inside the transaction (BookingService).
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement(<<<'SQL'
            ALTER TABLE booking_lines ADD CONSTRAINT booking_lines_no_overlap
            EXCLUDE USING gist (resource_id WITH =, tstzrange(starts_at, blocked_until, '[)') WITH &&)
            WHERE (holds AND exclusive)
        SQL);

        DB::unprepared(<<<'SQL'
            -- A line holds exactly when its booking is approved or completed.
            CREATE OR REPLACE FUNCTION booking_lines_set_holds() RETURNS trigger AS $$
            BEGIN
                NEW.holds := EXISTS (SELECT 1 FROM bookings b WHERE b.id = NEW.booking_id AND b.status IN ('approved', 'completed'));
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER booking_lines_set_holds
            BEFORE INSERT OR UPDATE ON booking_lines
            FOR EACH ROW EXECUTE FUNCTION booking_lines_set_holds();

            CREATE OR REPLACE FUNCTION bookings_sync_line_holds() RETURNS trigger AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    -- The BEFORE trigger above recomputes holds from the new status.
                    UPDATE booking_lines SET holds = holds WHERE booking_id = NEW.id;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER bookings_sync_line_holds
            AFTER UPDATE OF status ON bookings
            FOR EACH ROW EXECUTE FUNCTION bookings_sync_line_holds();

            -- An exclusive resource: no holding line inside an active block,
            -- and no block over a holding line. (Pooled units are counted by
            -- the application under the resource row lock.)
            CREATE OR REPLACE FUNCTION booking_lines_guard_blocks() RETURNS trigger AS $$
            BEGIN
                IF NEW.holds AND NEW.exclusive AND EXISTS (
                    SELECT 1 FROM resource_blocks x
                    WHERE x.resource_id = NEW.resource_id
                      AND x.cancelled_at IS NULL
                      AND tstzrange(x.starts_at, x.ends_at, '[)') && tstzrange(NEW.starts_at, NEW.blocked_until, '[)')
                ) THEN
                    RAISE EXCEPTION 'booking overlaps a resource block' USING ERRCODE = '23P01';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            -- Runs after booking_lines_set_holds (triggers fire in name order).
            CREATE TRIGGER booking_lines_zguard_blocks
            BEFORE INSERT OR UPDATE ON booking_lines
            FOR EACH ROW EXECUTE FUNCTION booking_lines_guard_blocks();

            CREATE OR REPLACE FUNCTION resource_blocks_guard_lines() RETURNS trigger AS $$
            BEGIN
                IF NEW.cancelled_at IS NULL AND EXISTS (
                    SELECT 1 FROM booking_lines l
                    WHERE l.resource_id = NEW.resource_id
                      AND l.holds AND l.exclusive
                      AND tstzrange(l.starts_at, l.blocked_until, '[)') && tstzrange(NEW.starts_at, NEW.ends_at, '[)')
                ) THEN
                    RAISE EXCEPTION 'resource block overlaps an approved booking' USING ERRCODE = '23P01';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER resource_blocks_guard_lines
            BEFORE INSERT OR UPDATE OF resource_id, starts_at, ends_at, cancelled_at ON resource_blocks
            FOR EACH ROW EXECUTE FUNCTION resource_blocks_guard_lines();

            -- Status history is append-only (refuse_change: audit migration).
            CREATE TRIGGER booking_status_history_append_only
            BEFORE UPDATE OR DELETE ON booking_status_history
            FOR EACH ROW EXECUTE FUNCTION refuse_change();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS resource_blocks_guard_lines ON resource_blocks');
        DB::unprepared('DROP FUNCTION IF EXISTS resource_blocks_guard_lines()');
        Schema::dropIfExists('reference_counters');
        Schema::dropIfExists('booking_reminders');
        Schema::dropIfExists('booking_status_history');
        Schema::dropIfExists('booking_lines');
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('booking_series');
        DB::unprepared('DROP FUNCTION IF EXISTS booking_lines_set_holds()');
        DB::unprepared('DROP FUNCTION IF EXISTS bookings_sync_line_holds()');
        DB::unprepared('DROP FUNCTION IF EXISTS booking_lines_guard_blocks()');
    }
};
