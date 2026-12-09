<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalPolicy;
use App\Services\BookingService;
use App\Support\Audit;
use App\Support\Settings;
use App\Support\Tenant;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The workspace's organization, booking and notification settings. Sign-in
 * and session security are the platform's. Mail server, database and other
 * credentials stay in the protected .env file and are deliberately not
 * editable here.
 */
class SettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/edit', [
            'settings' => Settings::all(),
            'timezones' => DateTimeZone::listIdentifiers(),
            'events' => collect(Settings::NOTIFICATION_EVENTS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'policies' => collect(ApprovalPolicy::cases())->map(fn ($p) => ['value' => $p->value, 'label' => $p->label()]),
            'mail' => [
                'mailer' => config('mail.default'),
                'from' => config('mail.from.address'),
            ],
            'logo' => Settings::get('organization_logo') ? route('branding.logo', ['v' => substr(md5((string) Settings::get('organization_logo')), 0, 8)]) : null,
        ]);
    }

    public function update(Request $request, string $section, BookingService $bookings): RedirectResponse
    {
        $rules = match ($section) {
            'organization' => [
                'organization_name' => ['required', 'string', 'max:150'],
                'contact_email' => ['nullable', 'email', 'max:150'],
                'contact_phone' => ['nullable', 'string', 'max:40'],
                'address' => ['nullable', 'string', 'max:300'],
                'timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
                'date_format' => ['required', Rule::in(['d M Y', 'd/m/Y', 'm/d/Y', 'Y-m-d', 'j F Y'])],
                'time_format' => ['required', Rule::in(['H:i', 'g:i A'])],
                'working_days' => ['required', 'array', 'min:1'],
                'working_days.*' => ['integer', 'between:1,7'],
                'default_opens_at' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
                'default_closes_at' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/', 'after:default_opens_at'],
            ],
            'booking' => [
                'default_approval_policy' => ['required', Rule::enum(ApprovalPolicy::class)],
                'min_duration_minutes' => ['required', 'integer', 'min:5', 'max:600'],
                'max_duration_minutes' => ['required', 'integer', 'gte:min_duration_minutes', 'max:1440'],
                'max_advance_days' => ['required', 'integer', 'min:1', 'max:730'],
                'min_notice_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
                'cancellation_notice_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
                'modification_notice_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
                'buffer_minutes' => ['required', 'integer', 'min:0', 'max:120'],
                'recurrence_max_occurrences' => ['required', 'integer', 'min:2', 'max:'.config('booking.hard_limits.recurrence_occurrences')],
                'recurrence_max_months' => ['required', 'integer', 'min:1', 'max:24'],
                'reminder_minutes' => ['array', 'max:4'],
                'reminder_minutes.*' => ['integer', 'min:5', 'max:10080'],
                'auto_complete' => ['boolean'],
                'show_titles_to_staff' => ['boolean'],
            ],
            'notifications' => [
                'email_notifications' => ['boolean'],
                'notification_events' => ['required', 'array'],
                'notification_events.*' => ['boolean'],
                'email_footer' => ['nullable', 'string', 'max:300'],
            ],
            default => abort(404),
        };

        $values = $request->validate($rules);
        foreach (['working_days', 'reminder_minutes'] as $list) {
            if (isset($values[$list])) {
                $values[$list] = array_values(array_unique(array_map('intval', $values[$list])));
                sort($values[$list]);
            }
        }
        if ($section === 'booking') {
            $values['reminder_minutes'] ??= [];
            rsort($values['reminder_minutes']);
        }
        if ($section === 'notifications') {
            $values['notification_events'] = collect(Settings::NOTIFICATION_EVENTS)->keys()
                ->mapWithKeys(fn ($key) => [$key => (bool) ($values['notification_events'][$key] ?? false)])->all();
        }

        // A new buffer also moves the held span of every booking still to
        // come, in the same transaction (refused if bookings would collide).
        $buffered = null;
        [$old, $new] = DB::transaction(function () use ($section, $values, $bookings, &$buffered) {
            if ($section === 'booking' && (int) $values['buffer_minutes'] !== (int) Settings::get('buffer_minutes')) {
                $buffered = $bookings->applyBuffer((int) $values['buffer_minutes']);
            }

            return Settings::put($values);
        });
        if ($new !== []) {
            Audit::record('settings.updated', null, $old, $new + ($buffered !== null ? ['bookings_rebuffered' => $buffered] : []), 'Settings: '.$section);
        }

        return back()->with('success', $buffered !== null
            ? "Settings saved. The new buffer applies to {$buffered} upcoming booking(s)."
            : 'Settings saved.');
    }

    public function logo(Request $request): RedirectResponse
    {
        $request->validate([
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'remove' => ['boolean'],
        ]);

        $old = Settings::get('organization_logo');
        $path = null;
        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->store('branding/'.Tenant::id(), 'local');
        }
        if (is_string($old) && ($path !== null || $request->boolean('remove'))) {
            Storage::disk('local')->delete($old);
        }
        if ($path !== null || $request->boolean('remove')) {
            Settings::put(['organization_logo' => $path]);
            Audit::record('settings.updated', null, ['organization_logo' => $old], ['organization_logo' => $path], 'Settings: logo');
        }

        return back()->with('success', $path ? 'Logo updated.' : 'Logo removed.');
    }
}
