<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\User;
use App\Services\BookingVisibility;
use App\Support\Clock;
use App\Support\Present;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The calendar page and its feed. The feed filters every event through
 * BookingVisibility: people who may not see a meeting's details get
 * "Reserved" or "Private meeting" and no organizer, purpose or reference.
 * Rejected and cancelled bookings appear only to people who see them in
 * full.
 */
class CalendarController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('calendar/index', [
            'halls' => Hall::query()->orderBy('name')->get()->map(fn (Hall $h) => Present::hall($h)),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'initial' => [
                'hall' => $request->integer('hall') ?: null,
                'view' => $request->query('view'),
                'date' => $request->query('date'),
            ],
            'canBook' => $user->hasPermission('bookings.create'),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after:start'],
            'hall' => ['nullable', 'integer'],
            'department' => ['nullable', 'integer'],
            'status' => ['nullable', 'string'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $from = CarbonImmutable::parse($validated['start'])->utc();
        $to = CarbonImmutable::parse($validated['end'])->utc();
        if ($from->diffInDays($to) > 62) {
            $to = $from->addDays(62);
        }

        $statuses = array_values(array_intersect(explode(',', (string) ($validated['status'] ?? 'pending,approved,completed')), BookingStatus::values()));

        $bookings = Booking::query()->with('hall', 'organizer', 'department')
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->whereIn('status', $statuses ?: ['pending', 'approved', 'completed'])
            ->when($validated['hall'] ?? null, fn (Builder $q, $hall) => $q->where('hall_id', $hall))
            ->orderBy('starts_at')->limit(1500)->get()
            ->filter(function (Booking $b) use ($user) {
                // Pending, rejected and cancelled entries are shown only to
                // those who may see the booking: for everyone else, only
                // confirmed occupancy matters.
                return $b->status->holdsHall() || BookingVisibility::canSeeDetails($user, $b);
            });

        // Department and search filter only on what the viewer may see.
        if ($department = $validated['department'] ?? null) {
            $bookings = $bookings->filter(fn (Booking $b) => $b->department_id === (int) $department && BookingVisibility::canSeeSummary($user, $b));
        }
        if ($search = trim((string) ($validated['q'] ?? ''))) {
            $bookings = $bookings->filter(fn (Booking $b) => BookingVisibility::canSeeSummary($user, $b)
                && (stripos($b->title, $search) !== false || (BookingVisibility::canSeeDetails($user, $b) && stripos($b->reference, $search) !== false)));
        }

        $events = $bookings->map(function (Booking $b) use ($user) {
            $p = Present::booking($b, $user);

            return [
                'id' => 'b'.$b->id,
                'title' => $p['title'],
                'start' => $p['startsAt'],
                'end' => $p['endsAt'],
                'classNames' => ['ev-'.$b->status->value, 'ev-'.$p['visibility']],
                'extendedProps' => ['kind' => 'booking'] + $p,
            ];
        })->values()->all();

        $blocks = HallBlock::query()->with('hall')->active()
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->when($validated['hall'] ?? null, fn (Builder $q, $hall) => $q->where('hall_id', $hall))
            ->get();
        foreach ($blocks as $block) {
            $events[] = [
                'id' => 'x'.$block->id,
                'title' => $block->reason->label().': '.$block->title,
                'start' => Clock::iso($block->starts_at),
                'end' => Clock::iso($block->ends_at),
                'classNames' => ['ev-block'],
                'extendedProps' => [
                    'kind' => 'block',
                    'hall' => ['id' => $block->hall_id, 'name' => $block->hall->name],
                    'reason' => $block->reason->label(),
                    'notes' => $block->notes,
                    'startsAt' => Clock::iso($block->starts_at),
                    'endsAt' => Clock::iso($block->ends_at),
                ],
            ];
        }

        return response()->json($events);
    }

    /**
     * One day across every hall (the combined hall schedule): opening
     * hours, blocks and bookings per hall, already filtered for the viewer.
     */
    public function schedule(Request $request): JsonResponse
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date')) ? (string) $request->query('date') : Clock::today()->toDateString();
        /** @var User $user */
        $user = $request->user();
        [$from, $to] = Clock::range($date, $date);
        $weekday = CarbonImmutable::parse($date)->isoWeekday();

        $halls = Hall::query()->with('schedules')->where('status', '!=', 'inactive')->orderBy('name')->get();
        $bookings = Booking::query()->with('hall', 'organizer', 'department')
            ->whereIn('hall_id', $halls->pluck('id'))
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->whereIn('status', ['pending', 'approved', 'completed'])
            ->orderBy('starts_at')->get()
            ->filter(fn (Booking $b) => $b->status->holdsHall() || BookingVisibility::canSeeDetails($user, $b))
            ->groupBy('hall_id');
        $blocks = HallBlock::query()->active()->whereIn('hall_id', $halls->pluck('id'))
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get()->groupBy('hall_id');

        return response()->json([
            'date' => $date,
            'halls' => $halls->map(fn (Hall $h) => Present::hall($h) + [
                'hours' => ($s = $h->scheduleFor($weekday)) ? ['opens' => $s->opens(), 'closes' => $s->closes()] : null,
                'bookings' => $bookings->get($h->id, collect())->map(fn (Booking $b) => Present::booking($b, $user))->values(),
                'blocks' => $blocks->get($h->id, collect())->map(fn (HallBlock $x) => [
                    'id' => $x->id, 'title' => $x->title, 'reason' => $x->reason->label(),
                    'startsAt' => Clock::iso($x->starts_at), 'endsAt' => Clock::iso($x->ends_at),
                ])->values(),
            ])->values(),
        ]);
    }
}
