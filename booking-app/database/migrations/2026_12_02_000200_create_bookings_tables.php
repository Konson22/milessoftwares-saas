<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_series', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->string('reference', 30)->unique();
            $table->foreignId('hall_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('organizer_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            // daily | weekly | monthly
            $table->string('frequency', 10);
            $table->unsignedSmallInteger('interval')->default(1);
            // ISO weekdays for weekly series.
            $table->jsonb('weekdays')->nullable();
            $table->date('starts_on');
            $table->date('until')->nullable();
            $table->unsignedSmallInteger('max_occurrences')->nullable();
            $table->time('start_time');
            $table->time('end_time');
            // Dates the organizer chose to leave out (e.g. conflicts).
            $table->jsonb('excluded_dates')->nullable();
            $table->timestampsTz();
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id');
            $table->string('reference', 30)->unique();
            $table->foreignId('series_id')->nullable()->constrained('booking_series')->restrictOnDelete();
            $table->foreignId('hall_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('organizer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->text('purpose')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // ends_at plus the preparation buffer in force when it was booked:
            // the span the hall is held for (exclusion constraint below).
            $table->timestampTz('blocked_until');
            $table->unsignedInteger('participants');
            $table->text('additional_requirements')->nullable();
            $table->text('remarks')->nullable();
            // Staff without access to this booking see "Private meeting".
            $table->boolean('is_confidential')->default(false);
            $table->string('status', 20)->default('pending')->index();
            // manual | automatic: how the last approval decision was made.
            $table->string('approval_method', 20)->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('completed_at')->nullable();
            // An occurrence edited on its own, apart from its series.
            $table->boolean('is_series_exception')->default(false);
            $table->timestampsTz();

            $table->index(['organization_id', 'starts_at']);
            $table->index(['hall_id', 'starts_at']);
            $table->index(['organizer_id', 'starts_at']);
            $table->index(['department_id', 'starts_at']);
            $table->index('starts_at');
        });

        Schema::create('booking_equipment', function (Blueprint $table) {
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->primary(['booking_id', 'equipment_id']);
        });

        // Every status change, approval decisions included (method + reason).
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

        // Reminders already sent, so a retried job never sends one twice.
        Schema::create('booking_reminders', function (Blueprint $table) {
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('minutes_before');
            $table->timestampTz('sent_at')->useCurrent();
            $table->primary(['booking_id', 'minutes_before']);
        });

        DB::statement('CREATE SEQUENCE IF NOT EXISTS booking_reference_seq');
        DB::statement('CREATE SEQUENCE IF NOT EXISTS series_reference_seq');

        DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_time_order CHECK (ends_at > starts_at AND blocked_until >= ends_at)');
        DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_status_valid CHECK (status IN ('pending','approved','rejected','cancelled','completed'))");

        // The database-level guarantee against double-booking: two held
        // bookings (approved or completed) of one hall can never overlap.
        // Half-open ranges: 09:00-10:00 and 10:00-11:00 do not overlap.
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement(<<<'SQL'
            ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
            EXCLUDE USING gist (hall_id WITH =, tstzrange(starts_at, blocked_until, '[)') WITH &&)
            WHERE (status IN ('approved', 'completed'))
        SQL);

        DB::statement('ALTER TABLE hall_blocks ADD CONSTRAINT hall_blocks_time_order CHECK (ends_at > starts_at)');

        // Bookings and blocks live in different tables, so an exclusion
        // constraint cannot span them: these triggers refuse an approved
        // booking inside an active block and a block over an approved
        // booking. The application also locks the hall row for both writes,
        // so concurrent transactions cannot both pass the check.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION bookings_guard_blocks() RETURNS trigger AS $$
            BEGIN
                IF NEW.status = 'approved' AND EXISTS (
                    SELECT 1 FROM hall_blocks b
                    WHERE b.hall_id = NEW.hall_id
                      AND b.cancelled_at IS NULL
                      AND tstzrange(b.starts_at, b.ends_at, '[)') && tstzrange(NEW.starts_at, NEW.blocked_until, '[)')
                ) THEN
                    RAISE EXCEPTION 'booking overlaps a hall unavailability block' USING ERRCODE = '23P01';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER bookings_guard_blocks
            BEFORE INSERT OR UPDATE OF status, hall_id, starts_at, blocked_until ON bookings
            FOR EACH ROW EXECUTE FUNCTION bookings_guard_blocks();

            CREATE OR REPLACE FUNCTION hall_blocks_guard_bookings() RETURNS trigger AS $$
            BEGIN
                IF NEW.cancelled_at IS NULL AND EXISTS (
                    SELECT 1 FROM bookings k
                    WHERE k.hall_id = NEW.hall_id
                      AND k.status = 'approved'
                      AND tstzrange(k.starts_at, k.blocked_until, '[)') && tstzrange(NEW.starts_at, NEW.ends_at, '[)')
                ) THEN
                    RAISE EXCEPTION 'hall block overlaps an approved booking' USING ERRCODE = '23P01';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER hall_blocks_guard_bookings
            BEFORE INSERT OR UPDATE OF hall_id, starts_at, ends_at, cancelled_at ON hall_blocks
            FOR EACH ROW EXECUTE FUNCTION hall_blocks_guard_bookings();

            -- Status history is append-only.
            CREATE OR REPLACE FUNCTION refuse_change() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only', TG_TABLE_NAME;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER booking_status_history_append_only
            BEFORE UPDATE OR DELETE ON booking_status_history
            FOR EACH ROW EXECUTE FUNCTION refuse_change();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS hall_blocks_guard_bookings ON hall_blocks');
        DB::unprepared('DROP FUNCTION IF EXISTS hall_blocks_guard_bookings()');
        Schema::dropIfExists('booking_reminders');
        Schema::dropIfExists('booking_status_history');
        Schema::dropIfExists('booking_equipment');
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('booking_series');
        DB::unprepared('DROP FUNCTION IF EXISTS bookings_guard_blocks()');
        DB::unprepared('DROP FUNCTION IF EXISTS refuse_change()');
        DB::statement('DROP SEQUENCE IF EXISTS booking_reference_seq');
        DB::statement('DROP SEQUENCE IF EXISTS series_reference_seq');
    }
};
