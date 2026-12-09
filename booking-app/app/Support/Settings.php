<?php

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Each workspace's organization, booking and notification settings, edited
 * on the Settings page and stored as key/value rows per organization.
 * Defaults live here, so a new workspace works before anyone opens
 * Settings. Sign-in and session security are the platform's, not
 * Booking's. Infrastructure secrets (database, mail credentials) stay in
 * .env and are never stored here.
 */
final class Settings
{
    public const NOTIFICATION_EVENTS = [
        'submitted' => 'Booking request submitted (to the organizer)',
        'approval_request' => 'New approval request (to resource managers)',
        'approved' => 'Booking approved',
        'rejected' => 'Booking rejected',
        'modified' => 'Booking modified',
        'cancelled' => 'Booking cancelled',
        'reminder' => 'Upcoming booking reminder',
        'closure' => 'Unavailability affecting a booking',
        'slot_taken' => 'Requested slot given to another booking (to the organizer)',
        'expired' => 'Request expired without a decision (to the organizer)',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            // Organization
            // The workspace's name until someone changes it here.
            'organization_name' => app(CurrentTenant::class)->get()->displayName ?? 'Miles Booking',
            'organization_logo' => null,
            'contact_email' => null,
            'contact_phone' => null,
            'address' => null,
            'timezone' => 'Africa/Juba',
            'date_format' => 'd M Y',
            'time_format' => 'H:i',
            'working_days' => [1, 2, 3, 4, 5],
            'default_opens_at' => '08:00',
            'default_closes_at' => '17:00',

            // Booking
            'default_approval_policy' => 'manual',
            'min_duration_minutes' => 15,
            'max_duration_minutes' => 600,
            'max_advance_days' => 180,
            'min_notice_minutes' => 30,
            // Staff may cancel their own bookings until this long before the
            // start; people who manage bookings may cancel at any time.
            'cancellation_notice_minutes' => 0,
            'modification_notice_minutes' => 60,
            'buffer_minutes' => 0,
            'recurrence_max_occurrences' => 52,
            'recurrence_max_months' => 12,
            'reminder_minutes' => [1440, 60],
            'auto_complete' => true,
            'show_titles_to_staff' => true,

            // Notifications
            'email_notifications' => true,
            'notification_events' => array_fill_keys(array_keys(self::NOTIFICATION_EVENTS), true),
            'email_footer' => 'This message was sent by Miles Booking.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $tenant = app(CurrentTenant::class)->id();
        if ($tenant === null) {
            return self::defaults();
        }

        $stored = Cache::rememberForever(self::cacheKey($tenant), function () use ($tenant) {
            return DB::table('settings')->where('organization_id', $tenant)->pluck('value', 'key')
                ->map(fn ($value) => json_decode((string) $value, true))
                ->all();
        });

        $defaults = self::defaults();
        $settings = array_replace($defaults, Arr::only($stored, array_keys($defaults)));
        // Events added after a workspace saved its switches start switched on.
        $settings['notification_events'] = array_replace($defaults['notification_events'], (array) $settings['notification_events']);

        return $settings;
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Stores the given values and returns what changed: [old, new].
     *
     * @param  array<string, mixed>  $values
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function put(array $values): array
    {
        $tenant = Tenant::id();
        $current = self::all();
        $old = [];
        $new = [];

        foreach (Arr::only($values, array_keys(self::defaults())) as $key => $value) {
            if ($current[$key] === $value) {
                continue;
            }

            $old[$key] = $current[$key];
            $new[$key] = $value;
            DB::table('settings')->updateOrInsert(
                ['organization_id' => $tenant, 'key' => $key],
                ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()],
            );
        }

        Cache::forget(self::cacheKey($tenant));

        return [$old, $new];
    }

    private static function cacheKey(string $tenant): string
    {
        return 'booking.settings.'.$tenant;
    }

    public static function timezone(): string
    {
        return (string) self::get('timezone');
    }

    public static function eventEnabled(string $event): bool
    {
        $events = (array) self::get('notification_events');

        return (bool) ($events[$event] ?? true);
    }
}
