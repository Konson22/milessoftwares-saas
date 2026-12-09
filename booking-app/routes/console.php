<?php

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Platform\Workspaces;
use App\Services\BookingService;
use App\Services\Notifier;
use App\Support\Settings;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;

/*
 * Approved meetings that have ended become Completed (when Settings allow).
 * Completion is a proxy for use; the system records no attendance.
 */
Artisan::command('booking:complete-past {--workspace= : One organization id only}', function (BookingService $bookings) {
    $count = 0;
    $result = Workspaces::each(function () use ($bookings, &$count) {
        if (! Settings::get('auto_complete')) {
            return;
        }

        Booking::query()->where('status', BookingStatus::Approved->value)->where('ends_at', '<=', now())
            ->orderBy('id')->each(function (Booking $booking) use ($bookings, &$count) {
                $bookings->complete(null, $booking);
                $count++;
            });
    }, is_string($only = $this->option('workspace')) ? $only : null);

    $this->info("{$count} meetings marked completed in {$result['done']} workspaces.");

    return $result['failed'] === 0 ? 0 : 1;
})->purpose('Mark approved meetings that have ended as completed, in every workspace');

/*
 * Pending requests whose start time has passed: nobody can approve them
 * any more, so they become Expired and their organizers are told.
 */
Artisan::command('booking:expire-pending {--workspace= : One organization id only}', function (BookingService $bookings) {
    $count = 0;
    $result = Workspaces::each(function () use ($bookings, &$count) {
        Booking::query()->where('status', BookingStatus::Pending->value)->where('starts_at', '<=', now())
            ->orderBy('id')->each(function (Booking $booking) use ($bookings, &$count) {
                $count += $bookings->expire($booking) ? 1 : 0;
            });
    }, is_string($only = $this->option('workspace')) ? $only : null);

    $this->info("{$count} requests expired in {$result['done']} workspaces.");

    return $result['failed'] === 0 ? 0 : 1;
})->purpose('Expire pending requests nobody decided before their start time, in every workspace');

/*
 * Reminders before approved meetings, at each interval in Settings. A row
 * in booking_reminders is written first (primary key booking + interval),
 * so a re-run or retried job never sends the same reminder twice.
 */
Artisan::command('booking:send-reminders {--workspace= : One organization id only}', function (Notifier $notifier) {
    $sent = 0;
    $result = Workspaces::each(function () use ($notifier, &$sent) {
        $intervals = array_values(array_filter(array_map('intval', (array) Settings::get('reminder_minutes'))));
        if ($intervals === []) {
            return;
        }

        Booking::query()->with('lines.resource', 'organizer')
            ->where('status', BookingStatus::Approved->value)
            ->where('starts_at', '>', now())
            ->where('starts_at', '<=', now()->addMinutes(max($intervals)))
            ->orderBy('starts_at')
            ->each(function (Booking $booking) use ($intervals, $notifier, &$sent) {
                // Every interval whose time has come (and that existed when the
                // booking was made) is claimed, but the person gets one message.
                $due = array_filter($intervals, fn (int $m) => $booking->starts_at->lessThanOrEqualTo(now()->addMinutes($m))
                    && $booking->created_at->lessThan($booking->starts_at->subMinutes($m)));
                $claimed = 0;
                foreach ($due as $minutes) {
                    $claimed += DB::table('booking_reminders')->insertOrIgnore(['booking_id' => $booking->id, 'minutes_before' => $minutes, 'sent_at' => now()]);
                }
                if ($claimed > 0) {
                    $notifier->booking('reminder', $booking);
                    $sent++;
                }
            });
    }, is_string($only = $this->option('workspace')) ? $only : null);

    $this->info("{$sent} reminders sent in {$result['done']} workspaces.");

    return $result['failed'] === 0 ? 0 : 1;
})->purpose('Send upcoming meeting reminders, in every workspace');

/*
 * Fictional demonstration resources, people and bookings in one workspace
 * (slug or organization id). Never in production.
 */
Artisan::command('booking:demo-data {workspace : Workspace slug or organization id}', function (PlatformApi $platform) {
    if (app()->environment('production')) {
        $this->error('Demonstration data is never added in production.');

        return 1;
    }

    try {
        $organization = $platform->organization(is_string($workspace = $this->argument('workspace')) ? $workspace : '');
    } catch (NotVisible) {
        $this->error('Central does not know that workspace, or Booking may not see it.');

        return 1;
    }

    Workspaces::run($organization, fn () => DB::transaction(fn () => (new DemoSeeder)->setCommand($this)->run()));

    return 0;
})->purpose('Add fictional demonstration data to one workspace');

Schedule::command('booking:send-reminders')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('booking:complete-past')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('booking:expire-pending')->everyFiveMinutes()->withoutOverlapping();
