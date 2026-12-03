<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Fix (found by ADR-0039's PostgreSQL run): ADR-0037 added the hourly,
 * every-N-days, fortnightly and quarterly frequencies and widened the
 * columns, but the PostgreSQL CHECK constraints still allowed only daily,
 * weekly and monthly, so saving such a schedule or recurring task failed.
 * The constraints now allow exactly Recurrence::FREQUENCIES (tasks: the
 * day frequencies).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE log_schedules DROP CONSTRAINT IF EXISTS log_schedules_frequency_check;
            ALTER TABLE log_schedules ADD CONSTRAINT log_schedules_frequency_check
                CHECK (frequency IN ('daily', 'weekly', 'monthly', 'hourly', 'every_n_days', 'fortnightly', 'quarterly'));
            ALTER TABLE log_task_series DROP CONSTRAINT IF EXISTS log_task_series_frequency_check;
            ALTER TABLE log_task_series ADD CONSTRAINT log_task_series_frequency_check
                CHECK (frequency IN ('daily', 'weekly', 'monthly', 'every_n_days', 'fortnightly', 'quarterly'));
            SQL);
    }

    public function down(): void
    {
        // Narrowing again would reject rows saved since; the wider checks stay.
    }
};
