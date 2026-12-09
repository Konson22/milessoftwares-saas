<?php

namespace App\Reports;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Department;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\ResourceType;
use App\Models\User;
use App\Support\Clock;
use App\Support\Present;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Every report, computed from booking, resource and block records. One
 * scope applies to the page and its exports alike:
 *  - reports.view_all: every resource, department and user;
 *  - reports.view: the resources the person manages;
 *  - reports.view_own: the person's own bookings.
 *
 * Reserved utilization = approved + completed booked unit-hours / available
 * unit-hours (opening hours, or the whole day for resources available
 * around the clock, minus blocks; times the units of a pooled resource).
 * Completed hours are shown apart as "held (completed)": a proxy for use,
 * not verified attendance. Rejected and cancelled bookings never count.
 */
final class BookingReports
{
    public const TYPES = [
        'summary' => 'General booking summary',
        'utilization' => 'Resource utilization',
        'departments' => 'Department booking statistics',
        'users' => 'User booking statistics',
        'operations' => 'Approvals and cancellations',
        'history' => 'Booking history',
    ];

    /** @var array{level: string, resources: list<int>|null, user: string|null} */
    public readonly array $scope;

    /** @var array{from: string, to: string, resource: int|null, resource_type: int|null, department: int|null, user: string|null, status: string|null, group: string} */
    public readonly array $filters;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(public readonly User $viewer, array $input)
    {
        $this->scope = self::scopeFor($viewer) ?? abort(403);

        $today = Clock::today();
        $from = self::date($input['from'] ?? null) ?? $today->startOfMonth()->toDateString();
        $to = self::date($input['to'] ?? null) ?? $today->endOfMonth()->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        // At most two years per report.
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 731) {
            $to = CarbonImmutable::parse($from)->addDays(731)->toDateString();
        }

        $this->filters = [
            'from' => $from,
            'to' => $to,
            'resource' => isset($input['resource']) && $input['resource'] !== '' ? (int) $input['resource'] : null,
            'resource_type' => isset($input['resource_type']) && $input['resource_type'] !== '' ? (int) $input['resource_type'] : null,
            'department' => $this->scope['level'] === 'all' && isset($input['department']) && $input['department'] !== '' ? (int) $input['department'] : null,
            'user' => $this->scope['level'] !== 'own' && is_string($input['user'] ?? null) && Str::isUuid($input['user']) ? $input['user'] : null,
            'status' => in_array($input['status'] ?? null, BookingStatus::values(), true) ? $input['status'] : null,
            'group' => in_array($input['group'] ?? null, ['day', 'week', 'month', 'year'], true) ? $input['group'] : 'day',
        ];
    }

    /**
     * @return array{level: string, resources: list<int>|null, user: string|null}|null
     */
    public static function scopeFor(User $user): ?array
    {
        return match (true) {
            $user->hasPermission('reports.view_all') => ['level' => 'all', 'resources' => null, 'user' => null],
            $user->hasPermission('reports.view') && $user->managedResourceIds() !== [] => ['level' => 'resources', 'resources' => $user->managedResourceIds(), 'user' => null],
            $user->hasPermission('reports.view_own') => ['level' => 'own', 'resources' => null, 'user' => $user->id],
            default => null,
        };
    }

    /**
     * @return Builder<Booking>
     */
    public function bookings(): Builder
    {
        [$from, $to] = Clock::range($this->filters['from'], $this->filters['to']);

        return Booking::query()
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->when($this->scope['resources'] !== null, fn (Builder $q) => $q->forResources($this->scope['resources']))
            ->when($this->scope['user'] !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('organizer_id', $this->scope['user'])->orWhere('created_by', $this->scope['user'])))
            ->when($this->filters['resource'], fn (Builder $q, $resource) => $q->forResources([$resource]))
            ->when($this->filters['resource_type'], fn (Builder $q, $type) => $q->whereHas('lines.resource', fn (Builder $r) => $r->where('resource_type_id', $type)))
            ->when($this->filters['department'], fn (Builder $q, $d) => $q->where('department_id', $d))
            ->when($this->filters['user'], fn (Builder $q, $u) => $q->where('organizer_id', $u))
            ->when($this->filters['status'], fn (Builder $q, $s) => $q->where('status', $s));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\Resource>
     */
    public function resources(): \Illuminate\Database\Eloquent\Collection
    {
        return Resource::query()->with('type', 'schedules')
            ->when($this->scope['resources'] !== null, fn (Builder $q) => $q->whereKey($this->scope['resources']))
            ->when($this->filters['resource'], fn (Builder $q, $resource) => $q->whereKey($resource))
            ->when($this->filters['resource_type'], fn (Builder $q, $type) => $q->where('resource_type_id', $type))
            ->orderBy('name')->get();
    }

    /**
     * One report: type, title, columns, rows, totals, cards, chart, notes
     * and optionally an extra table.
     *
     * @return array<string, mixed>
     */
    public function build(string $type): array
    {
        $type = array_key_exists($type, self::TYPES) ? $type : 'summary';

        // The builder's own notes win over the empty default.
        return ['type' => $type, 'title' => self::TYPES[$type]] + match ($type) {
            'summary' => $this->summary(),
            'utilization' => $this->utilization(),
            'departments' => $this->departments(),
            'users' => $this->users(),
            'operations' => $this->operations(),
            'history' => $this->history(),
        } + ['notes' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(): array
    {
        $bookings = $this->bookings()->get(['id', 'status', 'starts_at', 'ends_at']);
        $tz = Clock::tz();
        $group = $this->filters['group'];

        $periods = $bookings->groupBy(function (Booking $b) use ($tz, $group) {
            $local = $b->starts_at->setTimezone($tz);

            return match ($group) {
                'week' => $local->startOfWeek()->toDateString(),
                'month' => $local->format('Y-m'),
                'year' => $local->format('Y'),
                default => $local->toDateString(),
            };
        })->sortKeys();

        $rows = $periods->map(function (Collection $items, string $period) use ($group) {
            $counts = $items->countBy(fn (Booking $b) => $b->status->value);
            $held = $items->filter(fn (Booking $b) => $b->status->holdsResources());

            return [
                'period' => match ($group) {
                    'week' => 'Week of '.CarbonImmutable::parse($period)->format('j M Y'),
                    'month' => CarbonImmutable::parse($period.'-01')->format('F Y'),
                    'year' => $period,
                    default => CarbonImmutable::parse($period)->format('D j M Y'),
                },
                'total' => $items->count(),
                'pending' => $counts['pending'] ?? 0,
                'approved' => $counts['approved'] ?? 0,
                'completed' => $counts['completed'] ?? 0,
                'rejected' => $counts['rejected'] ?? 0,
                'expired' => $counts['expired'] ?? 0,
                'cancelled' => $counts['cancelled'] ?? 0,
                'hours' => round($held->sum(fn (Booking $b) => $b->durationMinutes()) / 60, 1),
            ];
        })->values()->all();

        $counts = $bookings->countBy(fn (Booking $b) => $b->status->value);
        $held = $bookings->filter(fn (Booking $b) => $b->status->holdsResources());
        $heldMinutes = $held->sum(fn (Booking $b) => $b->durationMinutes());

        return [
            'columns' => [
                ['key' => 'period', 'label' => match ($group) {
                    'week' => 'Week', 'month' => 'Month', 'year' => 'Year', default => 'Day'
                }],
                ['key' => 'total', 'label' => 'Bookings', 'align' => 'right'],
                ['key' => 'pending', 'label' => 'Pending', 'align' => 'right'],
                ['key' => 'approved', 'label' => 'Approved', 'align' => 'right'],
                ['key' => 'completed', 'label' => 'Completed', 'align' => 'right'],
                ['key' => 'rejected', 'label' => 'Rejected', 'align' => 'right'],
                ['key' => 'expired', 'label' => 'Expired', 'align' => 'right'],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'align' => 'right'],
                ['key' => 'hours', 'label' => 'Reserved hours', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => [
                'period' => 'Total',
                'total' => $bookings->count(),
                'pending' => $counts['pending'] ?? 0,
                'approved' => $counts['approved'] ?? 0,
                'completed' => $counts['completed'] ?? 0,
                'rejected' => $counts['rejected'] ?? 0,
                'expired' => $counts['expired'] ?? 0,
                'cancelled' => $counts['cancelled'] ?? 0,
                'hours' => round($heldMinutes / 60, 1),
            ],
            'cards' => [
                ['label' => 'Bookings', 'value' => (string) $bookings->count()],
                ['label' => 'Confirmed (approved + completed)', 'value' => (string) $held->count()],
                ['label' => 'Reserved hours', 'value' => (string) round($heldMinutes / 60, 1)],
                ['label' => 'Average booking length', 'value' => $held->isEmpty() ? '—' : round($heldMinutes / $held->count()).' min'],
            ],
            'chart' => [
                'kind' => 'bar',
                'x' => 'period',
                'series' => [['key' => 'approved', 'label' => 'Approved'], ['key' => 'completed', 'label' => 'Completed'], ['key' => 'pending', 'label' => 'Pending'], ['key' => 'cancelled', 'label' => 'Cancelled'], ['key' => 'rejected', 'label' => 'Rejected'], ['key' => 'expired', 'label' => 'Expired']],
                'stacked' => true,
            ],
        ];
    }

    /**
     * Opening hours, blocks and approved lines per resource over the period,
     * in unit-hours (a pooled resource of 6 open 10 hours offers 60).
     *
     * @return array<string, mixed>
     */
    private function utilization(): array
    {
        $tz = Clock::tz();
        $resources = $this->resources();
        $ids = $resources->modelKeys();
        [$from, $to] = Clock::range($this->filters['from'], $this->filters['to']);
        $blocks = ResourceBlock::query()->active()->whereIn('resource_id', $ids)
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get()->groupBy('resource_id');
        $held = BookingLine::query()->holding()->with('booking:id,status,department_id,organizer_id')->whereIn('resource_id', $ids)
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->when($this->filters['department'], fn (Builder $q, $d) => $q->whereHas('booking', fn (Builder $b) => $b->where('department_id', $d)))
            ->when($this->scope['user'] !== null, fn (Builder $q) => $q->whereHas('booking', fn (Builder $b) => $b->where('organizer_id', $this->scope['user'])))
            ->get()->groupBy('resource_id');

        $rows = [];
        foreach ($resources as $resource) {
            $available = 0;
            $blocked = 0;
            $day = CarbonImmutable::parse($this->filters['from'], $tz);
            $last = CarbonImmutable::parse($this->filters['to'], $tz);
            $own = $blocks->get($resource->id, collect());

            while ($day->lessThanOrEqualTo($last)) {
                [$open, $close] = $this->openingOn($resource, $day);
                if ($open !== null) {
                    $available += (int) $open->diffInMinutes($close) * $resource->quantity;
                    if ($resource->isPooled()) {
                        // Blocks of some units: their units times the time they cover.
                        foreach ($own as $block) {
                            $blocked += self::coveredMinutes([[$block->starts_at, $block->ends_at]], $open, $close) * $block->unitsOf($resource);
                        }
                    } else {
                        $blocked += self::coveredMinutes(array_values($own->map(fn (ResourceBlock $b) => [$b->starts_at, $b->ends_at])->all()), $open, $close);
                    }
                }
                $day = $day->addDay();
            }

            $lines = $held->get($resource->id, collect());
            $minutes = fn (BookingLine $l) => (int) $l->starts_at->diffInMinutes($l->ends_at) * $l->quantity;
            $reserved = $lines->sum($minutes);
            $completed = $lines->filter(fn (BookingLine $l) => $l->booking->status === BookingStatus::Completed)->sum($minutes);
            $net = max(0, $available - $blocked);
            $peakHour = $lines->countBy(fn (BookingLine $l) => $l->starts_at->setTimezone($tz)->format('H:00'))->sortDesc()->keys()->first();
            $peakDay = $lines->countBy(fn (BookingLine $l) => $l->starts_at->setTimezone($tz)->format('l'))->sortDesc()->keys()->first();

            $rows[] = [
                'resource' => $resource->name,
                'type' => $resource->type->name,
                'units' => $resource->quantity,
                'bookings' => $lines->count(),
                'operating' => round($available / 60, 1),
                'blocked' => round($blocked / 60, 1),
                'available' => round($net / 60, 1),
                'reserved' => round($reserved / 60, 1),
                'completed' => round($completed / 60, 1),
                'free' => round(max(0, $net - $reserved) / 60, 1),
                'utilization' => $net > 0 ? round(min($reserved, $net) / $net * 100, 1) : 0.0,
                'peak' => $peakDay ? "{$peakDay}s, {$peakHour}" : '—',
            ];
        }

        $sum = fn (string $key) => round(array_sum(array_column($rows, $key)), 1);
        $net = $sum('available');

        return [
            'columns' => [
                ['key' => 'resource', 'label' => 'Resource'],
                ['key' => 'type', 'label' => 'Type'],
                ['key' => 'units', 'label' => 'Units', 'align' => 'right'],
                ['key' => 'bookings', 'label' => 'Bookings', 'align' => 'right'],
                ['key' => 'operating', 'label' => 'Operating h', 'align' => 'right'],
                ['key' => 'blocked', 'label' => 'Unavailable h', 'align' => 'right'],
                ['key' => 'available', 'label' => 'Available h', 'align' => 'right'],
                ['key' => 'reserved', 'label' => 'Reserved h', 'align' => 'right'],
                ['key' => 'completed', 'label' => 'Held (completed) h', 'align' => 'right'],
                ['key' => 'free', 'label' => 'Unreserved h', 'align' => 'right'],
                ['key' => 'utilization', 'label' => 'Reserved utilization %', 'align' => 'right'],
                ['key' => 'peak', 'label' => 'Peak booking period'],
            ],
            'rows' => $rows,
            'totals' => [
                'resource' => 'All resources', 'type' => '', 'units' => '', 'bookings' => array_sum(array_column($rows, 'bookings')),
                'operating' => $sum('operating'), 'blocked' => $sum('blocked'), 'available' => $net,
                'reserved' => $sum('reserved'), 'completed' => $sum('completed'), 'free' => $sum('free'),
                'utilization' => $net > 0 ? round($sum('reserved') / $net * 100, 1) : 0.0, 'peak' => '',
            ],
            'cards' => [
                ['label' => 'Reserved utilization', 'value' => ($net > 0 ? round($sum('reserved') / $net * 100, 1) : 0).'%'],
                ['label' => 'Reserved hours', 'value' => (string) $sum('reserved')],
                ['label' => 'Available operating hours', 'value' => (string) $net],
                ['label' => 'Unavailable (blocks)', 'value' => $sum('blocked').' h'],
            ],
            'chart' => ['kind' => 'bar', 'x' => 'resource', 'series' => [['key' => 'utilization', 'label' => 'Reserved utilization %']], 'stacked' => false],
            'notes' => [
                'Reserved utilization = approved and completed booking hours ÷ available operating hours (opening hours minus maintenance, repair and closure blocks). Resources available around the clock count 24 hours a day.',
                'For resources with several identical units, hours are unit-hours: 2 projectors for 3 hours is 6 hours.',
                'Bookings that run across several days count once, from their start date. Held (completed) hours are bookings marked completed: a proxy for actual use, not verified attendance.',
                'Rejected and cancelled bookings are not counted.',
            ],
        ];
    }

    /**
     * When the resource can be used on a day: [open, close], or [null, null].
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private function openingOn(Resource $resource, CarbonImmutable $day): array
    {
        if ($resource->hours_mode->value === 'always') {
            return [$day->startOfDay(), $day->startOfDay()->addDay()];
        }
        $schedule = $resource->scheduleFor($day->isoWeekday());
        if ($schedule === null) {
            return [null, null];
        }

        return [
            CarbonImmutable::parse($day->toDateString().' '.$schedule->opens(), $day->getTimezone()),
            CarbonImmutable::parse($day->toDateString().' '.$schedule->closes(), $day->getTimezone()),
        ];
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $spans
     */
    public static function coveredMinutes(array $spans, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $clipped = [];
        foreach ($spans as [$s, $e]) {
            $s = $s->greaterThan($from) ? $s : $from;
            $e = $e->lessThan($to) ? $e : $to;
            if ($e->greaterThan($s)) {
                $clipped[] = [$s->getTimestamp(), $e->getTimestamp()];
            }
        }
        usort($clipped, fn ($a, $b) => $a[0] <=> $b[0]);

        $total = 0;
        $current = null;
        foreach ($clipped as $span) {
            if ($current === null || $span[0] > $current[1]) {
                if ($current !== null) {
                    $total += $current[1] - $current[0];
                }
                $current = $span;
            } else {
                $current[1] = max($current[1], $span[1]);
            }
        }
        if ($current !== null) {
            $total += $current[1] - $current[0];
        }

        return intdiv($total, 60);
    }

    /**
     * @return array<string, mixed>
     */
    private function departments(): array
    {
        $bookings = $this->bookings()->with('lines.resource')->get();
        $names = Department::query()->pluck('name', 'id');

        $rows = $bookings->groupBy(fn (Booking $b) => $b->department_id ?? 0)->map(function (Collection $items, int $id) use ($names) {
            $held = $items->filter(fn (Booking $b) => $b->status->holdsResources());

            return [
                'department' => $id ? ($names[$id] ?? 'Unknown') : 'No department',
                'bookings' => $items->count(),
                'confirmed' => $held->count(),
                'completed' => $items->where('status', BookingStatus::Completed)->count(),
                'cancelled' => $items->where('status', BookingStatus::Cancelled)->count(),
                'rejected' => $items->where('status', BookingStatus::Rejected)->count(),
                'hours' => round($held->sum(fn (Booking $b) => $b->durationMinutes()) / 60, 1),
                'cancellationRate' => $items->count() ? round($items->where('status', BookingStatus::Cancelled)->count() / $items->count() * 100, 1) : 0,
                'topResource' => self::mostUsed($held),
            ];
        })->sortByDesc('bookings')->values()->all();

        return $this->tabular(array_values($rows), [
            ['key' => 'department', 'label' => 'Department'],
            ['key' => 'bookings', 'label' => 'Bookings', 'align' => 'right'],
            ['key' => 'confirmed', 'label' => 'Confirmed', 'align' => 'right'],
            ['key' => 'completed', 'label' => 'Completed', 'align' => 'right'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'align' => 'right'],
            ['key' => 'rejected', 'label' => 'Rejected', 'align' => 'right'],
            ['key' => 'hours', 'label' => 'Reserved hours', 'align' => 'right'],
            ['key' => 'cancellationRate', 'label' => 'Cancellation %', 'align' => 'right'],
            ['key' => 'topResource', 'label' => 'Most used resource'],
        ], 'department', ['kind' => 'bar', 'x' => 'department', 'series' => [['key' => 'hours', 'label' => 'Reserved hours']], 'stacked' => false]);
    }

    /**
     * @return array<string, mixed>
     */
    private function users(): array
    {
        $bookings = $this->bookings()->with('lines.resource', 'organizer.member.department', 'department')->get();

        $rows = $bookings->groupBy('organizer_id')->map(function (Collection $items) {
            $held = $items->filter(fn (Booking $b) => $b->status->holdsResources());
            $first = $items->first();

            return [
                'user' => $first->organizer->name,
                'department' => $first->organizer->member?->department->name ?? ($first->department->name ?? '—'),
                'bookings' => $items->count(),
                'confirmed' => $held->count(),
                'cancelled' => $items->where('status', BookingStatus::Cancelled)->count(),
                'rejected' => $items->where('status', BookingStatus::Rejected)->count(),
                'hours' => round($held->sum(fn (Booking $b) => $b->durationMinutes()) / 60, 1),
                'topResource' => self::mostUsed($items),
            ];
        })->sortByDesc('bookings')->values()->all();

        return $this->tabular(array_values($rows), [
            ['key' => 'user', 'label' => 'Organizer'],
            ['key' => 'department', 'label' => 'Department'],
            ['key' => 'bookings', 'label' => 'Bookings', 'align' => 'right'],
            ['key' => 'confirmed', 'label' => 'Confirmed', 'align' => 'right'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'align' => 'right'],
            ['key' => 'rejected', 'label' => 'Rejected', 'align' => 'right'],
            ['key' => 'hours', 'label' => 'Reserved hours', 'align' => 'right'],
            ['key' => 'topResource', 'label' => 'Most used resource'],
        ], 'user', null);
    }

    /**
     * @return array<string, mixed>
     */
    private function operations(): array
    {
        $bookings = $this->bookings()->with('lines.resource')->get();
        $decided = $bookings->filter(fn (Booking $b) => $b->decided_at !== null && $b->approval_method === 'manual');

        // A booking of several resources counts under each of them.
        $byResource = [];
        foreach ($bookings as $booking) {
            foreach ($booking->lines as $line) {
                $byResource[$line->resource->name][$booking->id] = $booking;
            }
        }
        ksort($byResource);

        $rows = collect($byResource)->map(fn (array $items) => collect($items))->map(function (Collection $items, string $resource) {
            $manual = $items->filter(fn (Booking $b) => $b->decided_at !== null && $b->approval_method === 'manual');
            $hours = $manual->map(fn (Booking $b) => $b->created_at->diffInMinutes($b->decided_at) / 60)->sort()->values();

            return [
                'resource' => $resource,
                'requests' => $items->count(),
                'pending' => $items->where('status', BookingStatus::Pending)->count(),
                'approvedManual' => $manual->filter(fn (Booking $b) => in_array($b->status, [BookingStatus::Approved, BookingStatus::Completed, BookingStatus::Cancelled], true))->count(),
                'approvedAuto' => $items->where('approval_method', 'automatic')->count(),
                'rejected' => $items->where('status', BookingStatus::Rejected)->count(),
                'cancelled' => $items->where('status', BookingStatus::Cancelled)->count(),
                'avgTurnaround' => $hours->isEmpty() ? '—' : round($hours->avg(), 1),
                'medianTurnaround' => $hours->isEmpty() ? '—' : round((float) $hours[intdiv($hours->count(), 2)], 1),
            ];
        })->values()->all();

        $reasons = $bookings->where('status', BookingStatus::Cancelled)
            ->countBy(fn (Booking $b) => trim((string) $b->cancellation_reason) !== '' ? mb_strimwidth(trim((string) $b->cancellation_reason), 0, 80, '…') : 'No reason given')
            ->sortDesc()->take(10);
        $all = $decided->map(fn (Booking $b) => $b->created_at->diffInMinutes($b->decided_at) / 60);

        return [
            'columns' => [
                ['key' => 'resource', 'label' => 'Resource'],
                ['key' => 'requests', 'label' => 'Requests', 'align' => 'right'],
                ['key' => 'pending', 'label' => 'Pending', 'align' => 'right'],
                ['key' => 'approvedManual', 'label' => 'Approved by manager', 'align' => 'right'],
                ['key' => 'approvedAuto', 'label' => 'Approved automatically', 'align' => 'right'],
                ['key' => 'rejected', 'label' => 'Rejected', 'align' => 'right'],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'align' => 'right'],
                ['key' => 'avgTurnaround', 'label' => 'Avg. approval time (h)', 'align' => 'right'],
                ['key' => 'medianTurnaround', 'label' => 'Median approval time (h)', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => [
                'resource' => 'All bookings',
                'requests' => $bookings->count(),
                'pending' => $bookings->where('status', BookingStatus::Pending)->count(),
                'approvedManual' => $decided->filter(fn (Booking $b) => in_array($b->status, [BookingStatus::Approved, BookingStatus::Completed, BookingStatus::Cancelled], true))->count(),
                'approvedAuto' => $bookings->where('approval_method', 'automatic')->count(),
                'rejected' => $bookings->where('status', BookingStatus::Rejected)->count(),
                'cancelled' => $bookings->where('status', BookingStatus::Cancelled)->count(),
                'avgTurnaround' => $all->isEmpty() ? '—' : round($all->avg(), 1),
                'medianTurnaround' => '',
            ],
            'cards' => [
                ['label' => 'Pending requests', 'value' => (string) $bookings->where('status', BookingStatus::Pending)->count()],
                ['label' => 'Average approval time', 'value' => $all->isEmpty() ? '—' : round($all->avg(), 1).' h'],
                ['label' => 'Rejected', 'value' => (string) $bookings->where('status', BookingStatus::Rejected)->count()],
                ['label' => 'Cancelled', 'value' => (string) $bookings->where('status', BookingStatus::Cancelled)->count()],
            ],
            'chart' => null,
            'extra' => [
                'title' => 'Cancellation reasons',
                'columns' => [['key' => 'reason', 'label' => 'Reason'], ['key' => 'count', 'label' => 'Cancellations', 'align' => 'right']],
                'rows' => $reasons->map(fn ($count, $reason) => ['reason' => $reason, 'count' => $count])->values()->all(),
            ],
            'notes' => ['Approval time runs from the request to the final decision; automatic approvals are excluded from it.', 'A booking of several resources is counted under each of them; the totals count it once.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function history(): array
    {
        $limit = (int) config('booking.hard_limits.report_rows');
        $bookings = $this->bookings()->with('lines.resource.type', 'organizer', 'department')->orderBy('starts_at')->limit($limit + 1)->get();
        $truncated = $bookings->count() > $limit;

        $rows = $bookings->take($limit)->map(function (Booking $b) {
            $p = Present::booking($b, $this->viewer);

            return [
                'reference' => $p['reference'] ?? '—',
                'date' => $p['dateLabel'],
                'time' => $p['multiDay'] ? $p['start'].' – '.$p['endDateLabel'].' '.$p['end'] : $p['start'].'–'.$p['end'],
                'resources' => $p['resourceLabel'],
                'title' => $p['title'],
                'organizer' => $p['organizer']['name'] ?? '—',
                'department' => $p['department']['code'] ?? '—',
                'participants' => $p['participants'] ?? '—',
                'status' => ucfirst($p['status']),
                'hours' => round($b->durationMinutes() / 60, 2),
            ];
        })->values()->all();

        return [
            'columns' => [
                ['key' => 'reference', 'label' => 'Reference'],
                ['key' => 'date', 'label' => 'Date'],
                ['key' => 'time', 'label' => 'Time'],
                ['key' => 'resources', 'label' => 'Resources'],
                ['key' => 'title', 'label' => 'Booking'],
                ['key' => 'organizer', 'label' => 'Organizer'],
                ['key' => 'department', 'label' => 'Dept.'],
                ['key' => 'participants', 'label' => 'People', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'hours', 'label' => 'Hours', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['reference' => 'Total', 'date' => count($rows).' bookings', 'time' => '', 'resources' => '', 'title' => '', 'organizer' => '', 'department' => '', 'participants' => '', 'status' => '', 'hours' => round(array_sum(array_column($rows, 'hours')), 2)],
            'cards' => [],
            'chart' => null,
            'notes' => $truncated ? ["Only the first {$limit} bookings are listed; narrow the filters to see the rest."] : [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{key: string, label: string, align?: string}>  $columns
     * @param  array<string, mixed>|null  $chart
     * @return array<string, mixed>
     */
    private function tabular(array $rows, array $columns, string $labelKey, ?array $chart): array
    {
        $totals = [];
        foreach ($columns as $column) {
            $values = array_column($rows, $column['key']);
            $totals[$column['key']] = ($column['align'] ?? null) === 'right' && ! str_contains($column['key'], 'Rate')
                ? round(array_sum(array_map('floatval', $values)), 1)
                : '';
        }
        $totals[$labelKey] = 'Total';

        return [
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $rows === [] ? null : $totals,
            'cards' => [],
            'chart' => $chart,
        ];
    }

    /**
     * The filters in words, for export headers.
     *
     * @return list<string>
     */
    public function describeFilters(): array
    {
        $lines = ['Period: '.CarbonImmutable::parse($this->filters['from'])->format('j M Y').' – '.CarbonImmutable::parse($this->filters['to'])->format('j M Y')];
        if ($this->filters['resource']) {
            $lines[] = 'Resource: '.Resource::query()->whereKey($this->filters['resource'])->value('name');
        }
        if ($this->filters['resource_type']) {
            $lines[] = 'Type: '.ResourceType::query()->whereKey($this->filters['resource_type'])->value('name');
        }
        if ($this->filters['department']) {
            $lines[] = 'Department: '.Department::query()->whereKey($this->filters['department'])->value('name');
        }
        if ($this->filters['user']) {
            $lines[] = 'Organizer: '.User::query()->whereKey($this->filters['user'])->value('name');
        }
        if ($this->filters['status']) {
            $lines[] = 'Status: '.ucfirst((string) $this->filters['status']);
        }
        $lines[] = 'Scope: '.match ($this->scope['level']) {
            'all' => 'all resources',
            'resources' => 'resources managed by '.$this->viewer->name,
            default => 'bookings of '.$this->viewer->name,
        };

        return $lines;
    }

    /**
     * The resource booked most often among these bookings (lines loaded).
     *
     * @param  Collection<int, Booking>  $bookings
     */
    private static function mostUsed(Collection $bookings): string
    {
        return (string) ($bookings->flatMap(fn (Booking $b) => $b->lines->map(fn (BookingLine $l) => $l->resource->name))
            ->countBy()->sortDesc()->keys()->first() ?? '—');
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
