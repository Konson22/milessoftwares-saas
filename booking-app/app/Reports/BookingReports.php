<?php

namespace App\Reports;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Department;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\User;
use App\Support\Clock;
use App\Support\Present;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Every report, computed from booking, hall and block records. One scope
 * applies to the page and its exports alike:
 *  - reports.view_all: every hall, department and user;
 *  - reports.view: the halls the person manages;
 *  - reports.view_own: the person's own bookings.
 *
 * Reserved utilization = approved + completed booked hours / available
 * operating hours (opening hours minus blocks). Completed hours are shown
 * apart as "held (completed)": a proxy for use, not verified attendance.
 * Rejected and cancelled bookings never count toward utilization.
 */
final class BookingReports
{
    public const TYPES = [
        'summary' => 'General booking summary',
        'utilization' => 'Hall utilization',
        'departments' => 'Department booking statistics',
        'users' => 'User booking statistics',
        'operations' => 'Approvals and cancellations',
        'history' => 'Booking history',
    ];

    /** @var array{level: string, halls: list<int>|null, user: string|null} */
    public readonly array $scope;

    /** @var array{from: string, to: string, hall: int|null, department: int|null, user: string|null, status: string|null, group: string} */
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
            'hall' => isset($input['hall']) && $input['hall'] !== '' ? (int) $input['hall'] : null,
            'department' => $this->scope['level'] === 'all' && isset($input['department']) && $input['department'] !== '' ? (int) $input['department'] : null,
            'user' => $this->scope['level'] !== 'own' && is_string($input['user'] ?? null) && Str::isUuid($input['user']) ? $input['user'] : null,
            'status' => in_array($input['status'] ?? null, BookingStatus::values(), true) ? $input['status'] : null,
            'group' => in_array($input['group'] ?? null, ['day', 'week', 'month', 'year'], true) ? $input['group'] : 'day',
        ];
    }

    /**
     * @return array{level: string, halls: list<int>|null, user: string|null}|null
     */
    public static function scopeFor(User $user): ?array
    {
        return match (true) {
            $user->hasPermission('reports.view_all') => ['level' => 'all', 'halls' => null, 'user' => null],
            $user->hasPermission('reports.view') && $user->managedHallIds() !== [] => ['level' => 'halls', 'halls' => $user->managedHallIds(), 'user' => null],
            $user->hasPermission('reports.view_own') => ['level' => 'own', 'halls' => null, 'user' => $user->id],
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
            ->when($this->scope['halls'] !== null, fn (Builder $q) => $q->whereIn('hall_id', $this->scope['halls']))
            ->when($this->scope['user'] !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('organizer_id', $this->scope['user'])->orWhere('created_by', $this->scope['user'])))
            ->when($this->filters['hall'], fn (Builder $q, $hall) => $q->where('hall_id', $hall))
            ->when($this->filters['department'], fn (Builder $q, $d) => $q->where('department_id', $d))
            ->when($this->filters['user'], fn (Builder $q, $u) => $q->where('organizer_id', $u))
            ->when($this->filters['status'], fn (Builder $q, $s) => $q->where('status', $s));
    }

    /**
     * @return Collection<int, Hall>
     */
    public function halls(): Collection
    {
        return Hall::query()->with('schedules')
            ->when($this->scope['halls'] !== null, fn (Builder $q) => $q->whereKey($this->scope['halls']))
            ->when($this->filters['hall'], fn (Builder $q, $hall) => $q->whereKey($hall))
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
        $bookings = $this->bookings()->get(['id', 'status', 'starts_at', 'ends_at', 'hall_id']);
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
            $held = $items->filter(fn (Booking $b) => $b->status->holdsHall());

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
                'cancelled' => $counts['cancelled'] ?? 0,
                'hours' => round($held->sum(fn (Booking $b) => $b->durationMinutes()) / 60, 1),
            ];
        })->values()->all();

        $counts = $bookings->countBy(fn (Booking $b) => $b->status->value);
        $held = $bookings->filter(fn (Booking $b) => $b->status->holdsHall());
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
                'cancelled' => $counts['cancelled'] ?? 0,
                'hours' => round($heldMinutes / 60, 1),
            ],
            'cards' => [
                ['label' => 'Bookings', 'value' => (string) $bookings->count()],
                ['label' => 'Confirmed (approved + completed)', 'value' => (string) $held->count()],
                ['label' => 'Reserved hours', 'value' => (string) round($heldMinutes / 60, 1)],
                ['label' => 'Average meeting length', 'value' => $held->isEmpty() ? '—' : round($heldMinutes / $held->count()).' min'],
            ],
            'chart' => [
                'kind' => 'bar',
                'x' => 'period',
                'series' => [['key' => 'approved', 'label' => 'Approved'], ['key' => 'completed', 'label' => 'Completed'], ['key' => 'pending', 'label' => 'Pending'], ['key' => 'cancelled', 'label' => 'Cancelled'], ['key' => 'rejected', 'label' => 'Rejected']],
                'stacked' => true,
            ],
        ];
    }

    /**
     * Opening hours, blocks and bookings per hall over the period.
     *
     * @return array<string, mixed>
     */
    private function utilization(): array
    {
        $tz = Clock::tz();
        $halls = $this->halls();
        [$from, $to] = Clock::range($this->filters['from'], $this->filters['to']);
        $blocks = HallBlock::query()->active()->whereIn('hall_id', $halls->pluck('id'))
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get()->groupBy('hall_id');
        $held = Booking::query()->holding()->whereIn('hall_id', $halls->pluck('id'))
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->when($this->filters['department'], fn (Builder $q, $d) => $q->where('department_id', $d))
            ->when($this->scope['user'] !== null, fn (Builder $q) => $q->where('organizer_id', $this->scope['user']))
            ->get()->groupBy('hall_id');

        $rows = [];
        foreach ($halls as $hall) {
            $available = 0;
            $blocked = 0;
            $day = CarbonImmutable::parse($this->filters['from'], $tz);
            $last = CarbonImmutable::parse($this->filters['to'], $tz);
            $hallBlocks = $blocks->get($hall->id, collect());

            while ($day->lessThanOrEqualTo($last)) {
                $schedule = $hall->scheduleFor($day->isoWeekday());
                if ($schedule !== null) {
                    $open = CarbonImmutable::parse($day->toDateString().' '.$schedule->opens(), $tz);
                    $close = CarbonImmutable::parse($day->toDateString().' '.$schedule->closes(), $tz);
                    $available += (int) $open->diffInMinutes($close);
                    $blocked += self::coveredMinutes(array_values($hallBlocks->map(fn (HallBlock $b) => [$b->starts_at, $b->ends_at])->all()), $open, $close);
                }
                $day = $day->addDay();
            }

            $bookings = $held->get($hall->id, collect());
            $reserved = $bookings->sum(fn (Booking $b) => $b->durationMinutes());
            $completed = $bookings->where('status', BookingStatus::Completed)->sum(fn (Booking $b) => $b->durationMinutes());
            $net = max(0, $available - $blocked);
            $peakHour = $bookings->countBy(fn (Booking $b) => $b->starts_at->setTimezone($tz)->format('H:00'))->sortDesc()->keys()->first();
            $peakDay = $bookings->countBy(fn (Booking $b) => $b->starts_at->setTimezone($tz)->format('l'))->sortDesc()->keys()->first();

            $rows[] = [
                'hall' => $hall->name,
                'capacity' => $hall->capacity,
                'bookings' => $bookings->count(),
                'operating' => round($available / 60, 1),
                'blocked' => round($blocked / 60, 1),
                'available' => round($net / 60, 1),
                'reserved' => round($reserved / 60, 1),
                'completed' => round($completed / 60, 1),
                'free' => round(max(0, $net - $reserved) / 60, 1),
                'utilization' => $net > 0 ? round($reserved / $net * 100, 1) : 0.0,
                'peak' => $peakDay ? "{$peakDay}s, {$peakHour}" : '—',
            ];
        }

        $sum = fn (string $key) => round(array_sum(array_column($rows, $key)), 1);
        $net = $sum('available');

        return [
            'columns' => [
                ['key' => 'hall', 'label' => 'Hall'],
                ['key' => 'capacity', 'label' => 'Seats', 'align' => 'right'],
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
                'hall' => 'All halls', 'capacity' => '', 'bookings' => array_sum(array_column($rows, 'bookings')),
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
            'chart' => ['kind' => 'bar', 'x' => 'hall', 'series' => [['key' => 'utilization', 'label' => 'Reserved utilization %']], 'stacked' => false],
            'notes' => [
                'Reserved utilization = approved and completed booking hours ÷ available operating hours (opening hours minus maintenance, cleaning and closure blocks).',
                'Held (completed) hours are meetings marked completed: a proxy for actual use, not verified attendance (the system records no check-in).',
                'Rejected and cancelled bookings are not counted.',
            ],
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
        $bookings = $this->bookings()->with('hall')->get();
        $names = Department::query()->pluck('name', 'id');

        $rows = $bookings->groupBy(fn (Booking $b) => $b->department_id ?? 0)->map(function (Collection $items, int $id) use ($names) {
            $held = $items->filter(fn (Booking $b) => $b->status->holdsHall());

            return [
                'department' => $id ? ($names[$id] ?? 'Unknown') : 'No department',
                'bookings' => $items->count(),
                'confirmed' => $held->count(),
                'completed' => $items->where('status', BookingStatus::Completed)->count(),
                'cancelled' => $items->where('status', BookingStatus::Cancelled)->count(),
                'rejected' => $items->where('status', BookingStatus::Rejected)->count(),
                'hours' => round($held->sum(fn (Booking $b) => $b->durationMinutes()) / 60, 1),
                'cancellationRate' => $items->count() ? round($items->where('status', BookingStatus::Cancelled)->count() / $items->count() * 100, 1) : 0,
                'topHall' => $held->countBy(fn (Booking $b) => $b->hall->name)->sortDesc()->keys()->first() ?? '—',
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
            ['key' => 'topHall', 'label' => 'Most used hall'],
        ], 'department', ['kind' => 'bar', 'x' => 'department', 'series' => [['key' => 'hours', 'label' => 'Reserved hours']], 'stacked' => false]);
    }

    /**
     * @return array<string, mixed>
     */
    private function users(): array
    {
        $bookings = $this->bookings()->with('hall', 'organizer', 'department')->get();

        $rows = $bookings->groupBy('organizer_id')->map(function (Collection $items) {
            $held = $items->filter(fn (Booking $b) => $b->status->holdsHall());
            $first = $items->first();

            return [
                'user' => $first->organizer->name,
                'department' => $first->organizer->department->name ?? ($first->department->name ?? '—'),
                'bookings' => $items->count(),
                'confirmed' => $held->count(),
                'cancelled' => $items->where('status', BookingStatus::Cancelled)->count(),
                'rejected' => $items->where('status', BookingStatus::Rejected)->count(),
                'hours' => round($held->sum(fn (Booking $b) => $b->durationMinutes()) / 60, 1),
                'topHall' => $items->countBy(fn (Booking $b) => $b->hall->name)->sortDesc()->keys()->first() ?? '—',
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
            ['key' => 'topHall', 'label' => 'Most used hall'],
        ], 'user', null);
    }

    /**
     * @return array<string, mixed>
     */
    private function operations(): array
    {
        $bookings = $this->bookings()->with('hall')->get();
        $decided = $bookings->filter(fn (Booking $b) => $b->decided_at !== null && $b->approval_method === 'manual');

        $rows = $bookings->groupBy(fn (Booking $b) => $b->hall->name)->sortKeys()->map(function (Collection $items, string $hall) {
            $manual = $items->filter(fn (Booking $b) => $b->decided_at !== null && $b->approval_method === 'manual');
            $hours = $manual->map(fn (Booking $b) => $b->created_at->diffInMinutes($b->decided_at) / 60)->sort()->values();

            return [
                'hall' => $hall,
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
                ['key' => 'hall', 'label' => 'Hall'],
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
                'hall' => 'All halls',
                'requests' => $bookings->count(),
                'pending' => $bookings->where('status', BookingStatus::Pending)->count(),
                'approvedManual' => array_sum(array_column($rows, 'approvedManual')),
                'approvedAuto' => array_sum(array_column($rows, 'approvedAuto')),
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
            'notes' => ['Approval time runs from the request to the manager\'s decision; automatic approvals are excluded from it.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function history(): array
    {
        $limit = (int) config('booking.hard_limits.report_rows');
        $bookings = $this->bookings()->with('hall', 'organizer', 'department')->orderBy('starts_at')->limit($limit + 1)->get();
        $truncated = $bookings->count() > $limit;

        $rows = $bookings->take($limit)->map(function (Booking $b) {
            $p = Present::booking($b, $this->viewer);

            return [
                'reference' => $p['reference'] ?? '—',
                'date' => $p['dateLabel'],
                'time' => $p['start'].'–'.$p['end'],
                'hall' => $p['hall']['name'],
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
                ['key' => 'hall', 'label' => 'Hall'],
                ['key' => 'title', 'label' => 'Meeting'],
                ['key' => 'organizer', 'label' => 'Organizer'],
                ['key' => 'department', 'label' => 'Dept.'],
                ['key' => 'participants', 'label' => 'People', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'hours', 'label' => 'Hours', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['reference' => 'Total', 'date' => count($rows).' bookings', 'time' => '', 'hall' => '', 'title' => '', 'organizer' => '', 'department' => '', 'participants' => '', 'status' => '', 'hours' => round(array_sum(array_column($rows, 'hours')), 2)],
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
        if ($this->filters['hall']) {
            $lines[] = 'Hall: '.Hall::query()->whereKey($this->filters['hall'])->value('name');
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
            'all' => 'all halls',
            'halls' => 'halls managed by '.$this->viewer->name,
            default => 'bookings of '.$this->viewer->name,
        };

        return $lines;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
