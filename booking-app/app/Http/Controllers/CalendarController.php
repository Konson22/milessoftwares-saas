<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Enums\ResourceStatus;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Department;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\ResourceType;
use App\Models\User;
use App\Services\BookingVisibility;
use App\Support\Clock;
use App\Support\Present;
use App\Support\Search;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The calendar page and its feed. The feed filters every event through
 * BookingVisibility: people who may not see a booking's details get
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
            'resources' => Resource::query()->with('type')->orderBy('name')->get()->map(fn (Resource $r) => Present::resource($r))->values(),
            'types' => ResourceType::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'kind']),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'initial' => [
                'resource' => $request->integer('resource') ?: null,
                'type' => $request->integer('type') ?: null,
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
            'resource' => ['nullable', 'integer'],
            'type' => ['nullable', 'integer'],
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
        $search = trim((string) ($validated['q'] ?? ''));
        $resourceIds = $this->resourceFilter($validated);

        // Visibility, department and search narrow the query in SQL, so the
        // row limit only ever counts events this viewer can be shown; the
        // checks below then decide exactly what each event reveals.
        $bookings = BookingVisibility::scopeCalendar(Booking::query(), $user)->with('lines.resource.type', 'organizer', 'department')
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->whereIn('status', $statuses ?: ['pending', 'approved', 'completed'])
            ->when($resourceIds !== null, fn (Builder $q) => $q->forResources($resourceIds))
            ->when($validated['department'] ?? null, fn (Builder $q, $department) => $q->where('department_id', $department))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $s) => $s
                ->where('title', 'ilike', Search::contains($search))
                ->orWhere('reference', 'ilike', Search::contains($search))))
            ->orderBy('starts_at')->limit(1500)->get()
            // Pending, rejected and cancelled entries are shown only to those
            // who may see the booking: for everyone else, only confirmed
            // occupancy matters.
            ->filter(fn (Booking $b) => $b->status->holdsResources() || BookingVisibility::canSeeDetails($user, $b));

        // Department and search filter only on what the viewer may see.
        if ($department = $validated['department'] ?? null) {
            $bookings = $bookings->filter(fn (Booking $b) => $b->department_id === (int) $department && BookingVisibility::canSeeSummary($user, $b));
        }
        if ($search !== '') {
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

        $blocks = ResourceBlock::query()->with('resource')->active()
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->when($resourceIds !== null, fn (Builder $q) => $q->whereIn('resource_id', $resourceIds))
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
                    'resource' => ['id' => $block->resource_id, 'name' => $block->resource->name],
                    'units' => $block->quantity,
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
     * One day across every resource (optionally of one type): opening
     * hours, blocks and bookings per resource, already filtered for the
     * viewer.
     */
    public function schedule(Request $request): JsonResponse
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date')) ? (string) $request->query('date') : Clock::today()->toDateString();
        /** @var User $user */
        $user = $request->user();
        [$from, $to] = Clock::range($date, $date);
        $weekday = CarbonImmutable::parse($date)->isoWeekday();

        $resources = Resource::query()->with('type', 'schedules')->where('status', '!=', ResourceStatus::Inactive->value)
            ->when($request->integer('type'), fn (Builder $q, int $type) => $q->where('resource_type_id', $type))
            ->orderBy('name')->limit(80)->get();
        $ids = array_values(array_map('intval', $resources->modelKeys()));

        $bookings = Booking::query()->with('lines.resource.type', 'organizer', 'department')->forResources($ids)
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->whereIn('status', ['pending', 'approved', 'completed'])
            ->orderBy('starts_at')->get()
            ->filter(fn (Booking $b) => $b->status->holdsResources() || BookingVisibility::canSeeDetails($user, $b));
        $byResource = [];
        foreach ($bookings as $booking) {
            $presented = Present::booking($booking, $user);
            foreach ($booking->lines as $line) {
                /** @var BookingLine $line */
                $byResource[$line->resource_id][] = $presented + ['quantity' => $line->quantity];
            }
        }
        $blocks = ResourceBlock::query()->active()->whereIn('resource_id', $ids)
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get()->groupBy('resource_id');

        return response()->json([
            'date' => $date,
            'resources' => $resources->map(fn (Resource $r) => Present::resource($r) + [
                'hours' => $r->hours_mode->value === 'always'
                    ? ['opens' => '00:00', 'closes' => '24:00']
                    : (($s = $r->scheduleFor($weekday)) ? ['opens' => $s->opens(), 'closes' => $s->closes()] : null),
                'bookings' => $byResource[$r->id] ?? [],
                'blocks' => $blocks->get($r->id, collect())->map(fn (ResourceBlock $x) => [
                    'id' => $x->id, 'title' => $x->title, 'reason' => $x->reason->label(), 'units' => $x->quantity,
                    'startsAt' => Clock::iso($x->starts_at), 'endsAt' => Clock::iso($x->ends_at),
                ])->values(),
            ])->values(),
        ]);
    }

    /**
     * The resources the feed is narrowed to, or null for all of them.
     *
     * @param  array<string, mixed>  $validated
     * @return list<int>|null
     */
    private function resourceFilter(array $validated): ?array
    {
        if ($resource = $validated['resource'] ?? null) {
            return [(int) $resource];
        }
        if ($type = $validated['type'] ?? null) {
            return array_values(array_map('intval', Resource::query()->where('resource_type_id', $type)->pluck('id')->all()));
        }

        return null;
    }
}
