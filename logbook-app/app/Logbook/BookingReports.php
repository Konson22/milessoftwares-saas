<?php

namespace App\Logbook;

use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Booking tiles and reports (ADR-0036 phase 5): requests, reservations,
 * usage (actual against reserved), custody and returns, availability.
 * Hours, days and counts only, never amounts. Figures as of now are kept
 * apart from bookings still to come, so a full diary never reads as use.
 *
 * Who sees what: requests follow AssetRequests::visible (own, department,
 * or all); holds of rentals and trips, check-outs and availability are
 * shown to members who see all bookings or manage check-outs.
 */
final class BookingReports
{
    public const SECTIONS = ['requests', 'reservations', 'usage', 'returns', 'availability'];

    /** Reports need Read reports and some booking reach. */
    public static function views(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can('logbook.reports.view') && (self::wide($member) || AssetRequests::creates($member) || $member->can(AssetRequests::VIEW_DEPARTMENT));
    }

    /** Sees every hold and check-out, not only the requests in reach. */
    public static function wide(?Member $member = null): bool
    {
        $member ??= Member::current();

        return AssetRequests::seesAll($member) || AssetRequests::allocates($member) || AssetCheckouts::manages($member);
    }

    /**
     * Dashboard tiles: "now" (what is out, late, waiting) and "coming"
     * (bookings ahead), or null for members who do not handle bookings.
     *
     * @return array{now: array<string, int>, coming: array<string, int>}|null
     */
    public static function tiles(?CarbonImmutable $now = null): ?array
    {
        $member = Member::current();
        if (! self::wide($member)) {
            return null;
        }
        $now ??= CarbonImmutable::now();
        $local = $now->setTimezone(Workspace::current()->timezone ?? 'UTC');
        $open = fn () => AssetCheckout::query()->where('status', 'out');
        $ahead = fn () => AssetReservation::query()->whereIn('status', ['tentative', 'confirmed'])->where('starts_at', '>', $now);

        return [
            'now' => [
                'out' => $open()->count(),
                'overdue' => $open()->where('due_at', '<', $now)->count(),
                'awaitingConfirmation' => AssetCheckout::query()->where('status', 'pending')->count(),
                'awaitingDecision' => AssetRequest::query()->whereIn('status', ['submitted', 'under_review'])->count(),
                'awaitingAllocation' => AssetRequest::query()->whereIn('status', ['approved', 'partially_allocated'])->count(),
            ],
            'coming' => [
                'today' => $ahead()->where('starts_at', '<=', $local->endOfDay()->utc())->count(),
                'week' => $ahead()->where('starts_at', '<=', $local->addDays(7)->endOfDay()->utc())->count(),
                'flagged' => AssetReservation::query()->whereIn('status', ['tentative', 'confirmed'])->whereNotNull('flagged_at')->where('ends_at', '>', $now)->count(),
            ],
        ];
    }

    /**
     * @param  array{from: string, to: string, category?: string|null, department?: string|null}  $filters  local days
     * @return array<string, mixed>
     */
    public static function report(array $filters): array
    {
        [$from, $to] = self::period($filters);
        $now = CarbonImmutable::now();
        $wide = self::wide();

        return [
            'period' => ['from' => $filters['from'], 'to' => $filters['to'], 'hours' => round($from->diffInSeconds($to) / 3600, 1)],
            'wide' => $wide,
            'requests' => self::requests($filters, $from, $to),
            'reservations' => $wide ? self::reservations($filters, $from, $to, $now) : null,
            'usage' => $wide ? self::usage($filters, $from, $to, $now) : null,
            'returns' => $wide ? self::returns($filters, $from, $to, $now) : null,
            'availability' => $wide ? self::availability($filters, $from, $to, $now) : null,
        ];
    }

    /**
     * One section as an export table.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: list<string>, 2: list<list<mixed>>}
     */
    public static function table(string $section, array $filters): array
    {
        /** @var array{from: string, to: string, category?: string|null, department?: string|null} $filters */
        [$from, $to] = self::period($filters);
        $now = CarbonImmutable::now();
        abort_if($section !== 'requests' && ! self::wide(), 403);

        return match ($section) {
            'requests' => ['Asset requests', ['Reference', 'Requested by', 'Department', 'Purpose', 'Project', 'From', 'To', 'Status', 'Assets', 'Hours to decide'],
                array_values(array_map(fn (array $r) => [$r['reference'], $r['requester'], $r['department'], $r['purpose'], $r['project'], $r['from'], $r['to'], $r['statusLabel'], $r['assets'], $r['decisionHours']],
                    self::requests($filters, $from, $to)['rows']))],
            'reservations' => ['Reservations', ['Asset', 'Kind', 'Status', 'From', 'To', 'Hours', 'For', 'Project', 'Affected'],
                array_values(array_map(fn (array $r) => [$r['asset'], $r['kind'], $r['statusLabel'], $r['from'], $r['to'], $r['hours'], $r['for'], $r['project'], $r['flag']],
                    self::reservations($filters, $from, $to, $now)['rows']))],
            'usage' => ['Usage: actual against reserved', ['Asset', 'Category', 'Reserved hours', 'Checked-out hours', 'Actual of reserved', 'Bookings', 'Not collected'],
                array_values(array_map(fn (array $r) => [$r['asset'], $r['category'], $r['reserved'], $r['actual'], $r['ratio'] === null ? null : $r['ratio'].'%', $r['bookings'], $r['noShows']],
                    self::usage($filters, $from, $to, $now)['rows']))],
            'returns' => ['Custody and returns', ['Reference', 'Asset', 'Holder', 'Checked out', 'Due', 'Returned', 'Status', 'Late (hours)', 'Outcome'],
                array_values(array_map(fn (array $r) => [$r['reference'], $r['asset'], $r['holder'], $r['releasedAt'], $r['dueAt'], $r['returnedAt'], $r['statusLabel'], $r['lateHours'], $r['outcome']],
                    self::returns($filters, $from, $to, $now)['rows']))],
            'availability' => ['Availability', ['Asset', 'Category', 'Status now', 'Held hours', 'Held share', 'Blocking maintenance hours', 'Restricted now'],
                array_values(array_map(fn (array $r) => [$r['asset'], $r['category'], $r['status'], $r['held'], $r['heldShare'].'%', $r['maintenance'], $r['restricted'] ? 'Yes' : 'No'],
                    self::availability($filters, $from, $to, $now)['rows']))],
            default => abort(404),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public static function describe(array $filters): array
    {
        $out = ["{$filters['from']} to {$filters['to']}"];
        if (($filters['category'] ?? '') !== '') {
            $out[] = 'Category: '.(Models\ResourceCategory::query()->whereKey($filters['category'])->value('name') ?? '?');
        }
        if (($filters['department'] ?? '') !== '') {
            $out[] = 'Department: '.(Departments::names()[$filters['department']] ?? '?');
        }

        return $out;
    }

    // ---- Sections ----

    /**
     * Requests whose booked period touches the report period.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function requests(array $filters, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $category = self::filter($filters, 'category');
        $department = self::filter($filters, 'department');
        $requests = AssetRequest::query()->whereIn('id', AssetRequests::visible()->select('id'))
            ->where('status', '!=', 'draft')->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->when($department !== null, fn (Builder $q) => $q->where('department_id', $department))
            ->when($category !== null, fn (Builder $q) => $q->whereHas('lines', fn (Builder $l) => $l->where('category_id', $category)
                ->orWhereHas('resource', fn (Builder $r) => $r->where('category_id', $category))))
            ->with(['lines:id,request_id,quantity'])->orderBy('starts_at')->limit(2000)->get();
        $names = Departments::names();
        $byStatus = [];
        $byDepartment = [];
        $hours = [];
        $rows = [];
        foreach ($requests as $r) {
            $byStatus[$r->status] = ($byStatus[$r->status] ?? 0) + 1;
            $dep = $r->department_id !== null ? ($names[$r->department_id] ?? 'Department') : 'No department';
            $byDepartment[$dep] ??= ['department' => $dep, 'requests' => 0, 'approved' => 0, 'rejected' => 0];
            $byDepartment[$dep]['requests']++;
            if (in_array($r->status, ['approved', 'partially_allocated', 'allocated', 'closed'], true)) {
                $byDepartment[$dep]['approved']++;
            }
            if ($r->status === 'rejected') {
                $byDepartment[$dep]['rejected']++;
            }
            $decision = $r->submitted_at !== null && $r->decided_at !== null ? round($r->submitted_at->diffInSeconds($r->decided_at) / 3600, 1) : null;
            if ($decision !== null) {
                $hours[] = $decision;
            }
            $rows[] = [
                'id' => $r->id, 'reference' => $r->reference, 'requester' => Tasks::name($r->requested_by), 'department' => $r->department_id !== null ? ($names[$r->department_id] ?? null) : null,
                'purpose' => $r->purpose, 'project' => $r->project, 'from' => AssetAvailability::local($r->starts_at), 'to' => AssetAvailability::local($r->ends_at),
                'status' => $r->status, 'statusLabel' => AssetRequest::STATUSES[$r->status] ?? $r->status,
                'assets' => (int) $r->lines->sum('quantity'), 'decisionHours' => $decision,
            ];
        }
        $decided = ($byStatus['rejected'] ?? 0) + count(array_filter($rows, fn ($r) => in_array($r['status'], ['approved', 'partially_allocated', 'allocated', 'closed'], true)));

        return [
            'total' => count($rows),
            'byStatus' => array_map(fn ($s, $n) => ['status' => $s, 'label' => AssetRequest::STATUSES[$s] ?? $s, 'count' => $n], array_keys($byStatus), array_values($byStatus)),
            'byDepartment' => array_values($byDepartment),
            'approvalRate' => $decided > 0 ? round(($decided - ($byStatus['rejected'] ?? 0)) / $decided * 100, 1) : null,
            'medianDecisionHours' => self::median($hours),
            'rows' => $rows,
        ];
    }

    /**
     * Every hold over the period, by kind and status, with what was flagged.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function reservations(array $filters, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $holds = self::holds($filters, $from, $to)->with('resource:id,code,name')->orderBy('starts_at')->limit(2000)->get();
        $kinds = ['request' => 'Booking', 'rental' => 'Rental', 'trip' => 'Trip', 'manual' => 'Manual hold'];
        $byKind = [];
        $rows = [];
        foreach ($holds as $h) {
            $kind = $kinds[$h->source];
            $byKind[$kind] ??= ['kind' => $kind, 'count' => 0, 'hours' => 0.0, 'cancelled' => 0, 'expired' => 0];
            $byKind[$kind]['count']++;
            $hours = self::overlap($h->starts_at, $h->ends_at, $from, $to);
            if (in_array($h->status, ['cancelled', 'expired'], true)) {
                $byKind[$kind][$h->status]++;
            } else {
                $byKind[$kind]['hours'] += $hours;
            }
            $rows[] = [
                'asset' => $h->resource->label(), 'kind' => $kind, 'status' => $h->status, 'statusLabel' => AssetReservation::STATUSES[$h->status],
                'from' => AssetAvailability::local($h->starts_at), 'to' => AssetAvailability::local($h->ends_at), 'hours' => round($hours, 1),
                'for' => $h->for_user_id !== null ? Tasks::name($h->for_user_id) : null, 'project' => $h->project,
                'flag' => $h->flagged_at !== null && $h->ends_at->gt($now) ? $h->flag_reason : null, 'future' => $h->starts_at->gt($now),
            ];
        }

        return [
            'total' => count($rows),
            'future' => count(array_filter($rows, fn ($r) => $r['future'] && ! in_array($r['status'], ['cancelled', 'expired'], true))),
            'flagged' => count(array_filter($rows, fn ($r) => $r['flag'] !== null)),
            'byKind' => array_values(array_map(fn ($k) => [...$k, 'hours' => round($k['hours'], 1)], $byKind)),
            'rows' => $rows,
        ];
    }

    /**
     * Per asset: hours reserved (bookings that needed a check-out, up to
     * now) against hours actually checked out, and bookings never
     * collected. Bookings still ahead are left out: they are not use.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function usage(array $filters, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $end = $to->min($now);
        /** @var array<string, array{id: string, asset: string, category: string|null, reserved: float, actual: float, bookings: int, noShows: int}> $assets */
        $assets = [];
        $blank = fn (LogResource $r) => ['id' => $r->id, 'asset' => $r->label(), 'category' => $r->category?->name, 'reserved' => 0.0, 'actual' => 0.0, 'bookings' => 0, 'noShows' => 0];
        if ($end->gt($from)) {
            $holds = self::holds($filters, $from, $end)->where('source', 'request')->where('handover', true)
                ->whereIn('status', ['confirmed', 'active', 'completed', 'expired'])->with('resource:id,code,name,category_id', 'resource.category:id,name')->get();
            $collected = AssetCheckout::query()->whereIn('reservation_id', $holds->pluck('id'))->whereIn('status', ['out', 'returned', 'lost'])->pluck('reservation_id')->flip();
            foreach ($holds as $h) {
                $assets[$h->log_resource_id] ??= $blank($h->resource);
                $assets[$h->log_resource_id]['reserved'] += self::overlap($h->starts_at, $h->ends_at, $from, $end);
                $assets[$h->log_resource_id]['bookings']++;
                if (! isset($collected[$h->id]) && ($h->status === 'expired' || ($h->status === 'completed'))) {
                    $assets[$h->log_resource_id]['noShows']++;
                }
            }
            $checkouts = self::checkouts($filters, $from, $end)->whereNull('rental_item_id')->whereIn('status', ['out', 'returned', 'lost'])
                ->with('resource:id,code,name,category_id', 'resource.category:id,name')->get();
            foreach ($checkouts as $c) {
                $assets[$c->log_resource_id] ??= $blank($c->resource);
                $assets[$c->log_resource_id]['actual'] += self::overlap($c->confirmed_at ?? $c->released_at, $c->returned_at ?? $now, $from, $end);
            }
        }
        $rows = array_values(array_map(fn ($a) => [
            ...$a, 'reserved' => round($a['reserved'], 1), 'actual' => round($a['actual'], 1),
            'ratio' => $a['reserved'] > 0 ? round($a['actual'] / $a['reserved'] * 100, 1) : null,
        ], $assets));
        usort($rows, fn ($x, $y) => $y['reserved'] <=> $x['reserved']);
        $reserved = array_sum(array_column($rows, 'reserved'));
        $actual = array_sum(array_column($rows, 'actual'));

        return [
            'reserved' => round($reserved, 1), 'actual' => round($actual, 1),
            'ratio' => $reserved > 0 ? round($actual / $reserved * 100, 1) : null,
            'noShows' => array_sum(array_column($rows, 'noShows')),
            'rows' => $rows,
        ];
    }

    /**
     * Check-outs over the period: returned on time or late, outcomes,
     * what is still out and overdue now. Rentals included (by party).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function returns(array $filters, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $checkouts = self::checkouts($filters, $from, $to)->whereIn('status', ['out', 'returned', 'lost'])
            ->with('resource:id,code,name')->orderBy('released_at')->limit(2000)->get();
        $outcomes = [];
        $holders = [];
        $rows = [];
        $late = [];
        foreach ($checkouts as $c) {
            $holder = $c->holder_id !== null ? Tasks::name($c->holder_id) : ($c->party_name ?? 'Rental party');
            $back = $c->returned_at ?? ($c->status === 'out' ? $now : null);
            $lateHours = $back !== null && $back->gt($c->due_at) ? round($c->due_at->diffInSeconds($back) / 3600, 1) : null;
            $holders[$holder] ??= ['holder' => $holder, 'checkouts' => 0, 'late' => 0, 'issues' => 0];
            $holders[$holder]['checkouts']++;
            if ($lateHours !== null) {
                $holders[$holder]['late']++;
                $late[] = $lateHours;
            }
            if ($c->issue_id !== null) {
                $holders[$holder]['issues']++;
            }
            if ($c->outcome !== null) {
                $outcomes[$c->outcome] = ($outcomes[$c->outcome] ?? 0) + 1;
            }
            $rows[] = [
                'reference' => $c->reference, 'asset' => $c->resource->label(), 'holder' => $holder, 'rental' => $c->rental_item_id !== null,
                'releasedAt' => AssetAvailability::local($c->released_at), 'dueAt' => AssetAvailability::local($c->due_at),
                'returnedAt' => $c->returned_at !== null ? AssetAvailability::local($c->returned_at) : null,
                'status' => $c->status, 'statusLabel' => AssetCheckout::STATUSES[$c->status], 'lateHours' => $lateHours,
                'outcome' => $c->outcome !== null ? AssetCheckout::OUTCOMES[$c->outcome] : null,
            ];
        }
        $returned = count(array_filter($rows, fn ($r) => $r['status'] === 'returned'));

        return [
            'total' => count($rows), 'returned' => $returned,
            'onTime' => count(array_filter($rows, fn ($r) => $r['status'] === 'returned' && $r['lateHours'] === null)),
            'lateReturned' => count(array_filter($rows, fn ($r) => $r['status'] === 'returned' && $r['lateHours'] !== null)),
            'stillOut' => count(array_filter($rows, fn ($r) => $r['status'] === 'out')),
            'overdueNow' => count(array_filter($rows, fn ($r) => $r['status'] === 'out' && $r['lateHours'] !== null)),
            'lost' => count(array_filter($rows, fn ($r) => $r['status'] === 'lost')),
            'medianLateHours' => self::median($late),
            'outcomes' => array_map(fn ($o, $n) => ['outcome' => $o, 'label' => AssetCheckout::OUTCOMES[$o] ?? $o, 'count' => $n], array_keys($outcomes), array_values($outcomes)),
            'byHolder' => array_values($holders),
            'rows' => $rows,
        ];
    }

    /**
     * Per bookable asset: how much of the period was held, how much was
     * blocked by planned maintenance, and whether it is restricted now.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function availability(array $filters, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $category = self::filter($filters, 'category');
        $periodHours = max(1.0, $from->diffInSeconds($to) / 3600);
        $assets = LogResource::query()->where('kind', '!=', 'monitored_location')->whereNotIn('lifecycle_stage', ['decommissioned', 'disposed', 'retired'])
            ->when($category !== null, fn (Builder $q) => $q->where('category_id', $category))
            ->with('category:id,name')->orderBy('code')->limit(300)->get();
        $ids = $assets->pluck('id');
        $held = [];
        foreach (AssetReservation::query()->whereIn('log_resource_id', $ids)->whereIn('status', ['tentative', 'confirmed', 'active', 'completed'])
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get(['log_resource_id', 'starts_at', 'ends_at']) as $h) {
            $held[$h->log_resource_id] = ($held[$h->log_resource_id] ?? 0.0) + self::overlap($h->starts_at, $h->ends_at, $from, $to);
        }
        $blocked = [];
        foreach (Maintenance::query()->whereIn('resource_id', $ids)->where('blocks_use', true)->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereNotNull('planned_from')->whereNotNull('planned_to')->where('planned_from', '<', $to)->where('planned_to', '>', $from)
            ->get(['resource_id', 'planned_from', 'planned_to']) as $m) {
            assert($m->planned_from !== null && $m->planned_to !== null);
            $blocked[$m->resource_id] = ($blocked[$m->resource_id] ?? 0.0) + self::overlap($m->planned_from, $m->planned_to, $from, $to);
        }
        $rows = [];
        foreach ($assets as $r) {
            $restricted = array_filter(AssetAvailability::conflicts($r, $now, $now->addMinute(), AssetAvailability::INTERNAL),
                fn ($c) => in_array($c['kind'], ['lifecycle', 'safety', 'maintenance'], true)) !== [];
            $h = min($held[$r->id] ?? 0.0, $periodHours);
            $rows[] = [
                'id' => $r->id, 'asset' => $r->label(), 'category' => $r->category?->name, 'status' => $r->operational_status,
                'held' => round($h, 1), 'heldShare' => round($h / $periodHours * 100, 1), 'maintenance' => round($blocked[$r->id] ?? 0.0, 1), 'restricted' => $restricted,
            ];
        }

        return [
            'assets' => count($rows),
            'restrictedNow' => count(array_filter($rows, fn ($r) => $r['restricted'])),
            'heldShare' => $rows !== [] ? round(array_sum(array_column($rows, 'heldShare')) / count($rows), 1) : null,
            'rows' => $rows,
        ];
    }

    // ---- Helpers ----

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function period(array $filters): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';

        return [CarbonImmutable::parse((string) $filters['from'], $tz)->startOfDay()->utc(), CarbonImmutable::parse((string) $filters['to'], $tz)->endOfDay()->utc()];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<AssetReservation>
     */
    private static function holds(array $filters, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $category = self::filter($filters, 'category');
        $department = self::filter($filters, 'department');

        return AssetReservation::query()->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->when($department !== null, fn (Builder $q) => $q->where('department_id', $department))
            ->when($category !== null, fn (Builder $q) => $q->whereHas('resource', fn (Builder $r) => $r->where('category_id', $category)));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<AssetCheckout>
     */
    private static function checkouts(array $filters, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $category = self::filter($filters, 'category');
        $department = self::filter($filters, 'department');

        return AssetCheckout::query()->where('released_at', '<', $to)
            ->where(fn (Builder $q) => $q->whereNull('returned_at')->orWhere('returned_at', '>', $from))
            ->when($department !== null, fn (Builder $q) => $q->whereHas('reservation', fn (Builder $h) => $h->where('department_id', $department)))
            ->when($category !== null, fn (Builder $q) => $q->whereHas('resource', fn (Builder $r) => $r->where('category_id', $category)));
    }

    /** @param  array<string, mixed>  $filters */
    private static function filter(array $filters, string $key): ?string
    {
        $value = $filters[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Hours of [a, b) inside [from, to). */
    private static function overlap(CarbonImmutable $a, CarbonImmutable $b, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $start = $a->max($from);
        $end = $b->min($to);

        return $end->gt($start) ? $start->diffInSeconds($end) / 3600 : 0.0;
    }

    /** @param  list<float>  $values */
    private static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return round($n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2, 1);
    }
}
