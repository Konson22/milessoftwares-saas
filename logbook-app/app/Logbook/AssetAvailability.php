<?php

namespace App\Logbook;

use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\BookingPolicy;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\RentalItem;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The one availability service (ADR-0036 A1). Every workflow that puts a
 * hold on an asset (internal bookings, rentals, vehicle trips) asks here,
 * and nothing stores availability for the future: it is worked out from
 * the authoritative records each time.
 *
 * - Lifecycle: disposed, retired or decommissioned assets are never used.
 * - Safety: an open issue that takes it out of service, or a critical one
 *   that restricts it, and running maintenance that takes it out of
 *   service, block any period that has not ended yet (they last until
 *   cleared, so no end is known).
 * - Planned maintenance blocks its planned period only when it is marked
 *   as blocking use; reminders and plans never block.
 * - Holds (log_asset_reservations): exclusive holds (internal bookings,
 *   outbound hires, manual holds) block everything else; trips block
 *   exclusive bookings but not other trips; an inbound hire is the window
 *   the asset is ours to use, so use outside it is refused and it is never
 *   hired out again (no subleasing). A tentative hold counts only until
 *   its hold_until; an active hold past its end (not returned) keeps the
 *   asset from its start on with no end, because overdue never frees an
 *   asset (A8): nothing new is promised until it is back.
 * - A booking policy, where one exists, decides whether the asset may be
 *   booked internally or hired out. Assets without a policy behave as
 *   before.
 *
 * Periods are half-open [from, to): one ending at 10:00 and one starting
 * at 10:00 do not meet.
 */
final class AssetAvailability
{
    public const INTERNAL = 'internal';

    public const OUTBOUND = 'outbound';

    public const INBOUND = 'inbound';

    public const TRIP = 'trip';

    /** Only asks whether anything holds the asset (the asset page, the calendar). */
    public const ANY = 'any';

    public const VIEW = 'logbook.availability.view';

    private const NEVER = ['disposed', 'retired', 'decommissioned'];

    /**
     * Why the asset cannot be used for this purpose over [from, to); empty
     * when it can.
     *
     * @param  list<string>  $except  reservation ids to leave out (the caller's own holds)
     * @return list<array{kind: string, reason: string, reference: string|null, from: string|null, to: string|null}>
     */
    public static function conflicts(LogResource $resource, CarbonImmutable $from, CarbonImmutable $to, string $purpose, array $except = []): array
    {
        $out = [];
        $add = function (string $kind, string $reason, ?string $reference = null, ?CarbonImmutable $a = null, ?CarbonImmutable $b = null) use (&$out): void {
            $out[] = ['kind' => $kind, 'reason' => $reason, 'reference' => $reference, 'from' => $a !== null ? self::local($a) : null, 'to' => $b !== null ? self::local($b) : null];
        };
        $now = CarbonImmutable::now();

        if (in_array($resource->lifecycle_stage, self::NEVER, true)) {
            $add('lifecycle', 'It is '.strtolower(LogResource::LIFECYCLE[$resource->lifecycle_stage]).'.');

            return $out;
        }
        if ($purpose !== self::INBOUND && ($resource->operational_status === 'inactive' || $resource->lifecycle_stage === 'temporarily_inactive')) {
            $add('lifecycle', 'It is inactive.');
        }

        if ($to->gt($now) && $purpose !== self::INBOUND) {
            $issues = LogException::query()->where('resource_id', $resource->id)->where('restriction', '!=', 'none')
                ->whereNull('cleared_at')->where('status', '!=', 'duplicate')
                ->where(fn (Builder $q) => $q->where('restriction', 'out_of_service')->orWhere('severity', 'critical'))
                ->orderBy('created_at')->get(['reference', 'title', 'restriction', 'severity']);
            foreach ($issues as $issue) {
                $add('safety', ($issue->restriction === 'out_of_service' ? 'Out of service until cleared' : 'Critical issue, restricted until cleared').": {$issue->reference} {$issue->title}.", $issue->reference);
            }
            $running = Maintenance::query()->where('resource_id', $resource->id)->where('status', 'in_progress')->where('take_out_of_service', true)
                ->first(['reference', 'title']);
            if ($running !== null) {
                $add('maintenance', "Under maintenance until it is finished: {$running->reference} {$running->title}.", $running->reference);
            }
        }

        $planned = Maintenance::query()->where('resource_id', $resource->id)->whereIn('status', Maintenance::OPEN)->where('blocks_use', true)
            ->whereNotNull('planned_from')->whereNotNull('planned_to')
            ->where('planned_from', '<', $to)->where('planned_to', '>', $from)->orderBy('planned_from')
            ->get(['reference', 'title', 'planned_from', 'planned_to']);
        foreach ($planned as $work) {
            $add('maintenance', "Planned maintenance {$work->reference} {$work->title}", $work->reference, $work->planned_from, $work->planned_to);
        }

        $holds = self::holding()->where('log_resource_id', $resource->id)->whereNotIn('id', $except)->orderBy('starts_at')->get();
        $windows = $holds->filter(fn (AssetReservation $h) => self::isInboundWindow($h));
        foreach ($holds as $hold) {
            if (! self::overlaps($hold, $from, $to, $now)) {
                continue;
            }
            if (self::isInboundWindow($hold)) {
                if ($purpose === self::INBOUND) {
                    $add('rental', 'Already hired in over part of that time', $hold->reference ?? self::label($hold), $hold->starts_at, $hold->ends_at);
                }

                continue;
            }
            if ($purpose === self::ANY || $hold->exclusive || in_array($purpose, [self::INTERNAL, self::OUTBOUND], true)) {
                if (self::overdue($hold, $now)) {
                    $add($hold->source, 'Not back yet: it was due '.self::local($hold->ends_at).' and stays unavailable until returned', $hold->reference ?? self::label($hold));
                } else {
                    $add($hold->source, self::SOURCE_REASONS[$hold->source], $hold->reference ?? self::label($hold), $hold->starts_at, $hold->ends_at);
                }
            }
        }
        if ($windows->isNotEmpty()) {
            if ($purpose === self::OUTBOUND) {
                $add('rental', 'It is hired in from a provider and is not hired out again.');
            } elseif (in_array($purpose, [self::INTERNAL, self::TRIP], true) && ! $windows->contains(fn (AssetReservation $w) => $w->starts_at->lte($from) && $w->ends_at->gte($to))) {
                $add('rental', 'It is hired in only for '.$windows->map(fn (AssetReservation $w) => self::local($w->starts_at).' to '.self::local($w->ends_at))->implode('; ').'.');
            }
        }

        if (in_array($purpose, [self::INTERNAL, self::OUTBOUND], true) && ($policy = BookingPolicies::for($resource)) !== null) {
            $allowed = $purpose === self::INTERNAL ? BookingPolicy::INTERNAL : BookingPolicy::EXTERNAL;
            if (! in_array($policy->usage, $allowed, true)) {
                $add('policy', 'Its booking policy is "'.BookingPolicy::USAGES[$policy->usage].'": it is not '.($purpose === self::INTERNAL ? 'booked internally' : 'hired out').'.');
            }
        }

        return $out;
    }

    /** Sees when assets are taken: the asset page's Bookings tab and the calendar. */
    public static function views(): bool
    {
        return Gate::any([self::VIEW, 'logbook.assets.manage', Access::MANAGE, BookingPolicies::CONFIGURE]);
    }

    /** @param  list<string>  $except */
    public static function free(LogResource $resource, CarbonImmutable $from, CarbonImmutable $to, string $purpose, array $except = []): bool
    {
        return self::conflicts($resource, $from, $to, $purpose, $except) === [];
    }

    /**
     * Locks the assets and checks them inside the caller's transaction, so
     * two people booking the same asset are served one after the other;
     * the second sees the first's hold. Throws with every reason.
     *
     * @param  list<string>  $resourceIds
     * @param  list<string>  $except
     */
    public static function claim(array $resourceIds, CarbonImmutable $from, CarbonImmutable $to, string $purpose, array $except = [], string $field = 'resource_ids'): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('AssetAvailability::claim runs inside a transaction.');
        }
        if (! $to->gt($from)) {
            throw ValidationException::withMessages([$field => 'The end comes after the start.']);
        }
        $ids = array_values(array_unique($resourceIds));
        sort($ids);
        $assets = LogResource::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $messages = [];
        foreach ($assets as $asset) {
            foreach (self::conflicts($asset, $from, $to, $purpose, $except) as $c) {
                $when = $c['from'] !== null ? " ({$c['from']} to {$c['to']})" : '';
                $ref = $c['reference'] !== null && ! str_contains($c['reason'], $c['reference']) ? " {$c['reference']}" : '';
                $messages[] = "{$asset->label()}: ".rtrim($c['reason'], '.')."{$ref}{$when}.";
            }
        }
        if ($messages !== []) {
            throw ValidationException::withMessages([$field => 'Not available: '.implode(' ', array_unique($messages))]);
        }
    }

    /**
     * Creates or updates the hold a record stands for. On PostgreSQL the
     * exclusion constraint is the last guard: a clash it catches comes
     * back as a validation error, not a server error.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function hold(string $resourceId, string $source, ?string $sourceId, array $attributes, string $field = 'resource_ids'): AssetReservation
    {
        $hold = $sourceId === null ? new AssetReservation : AssetReservation::query()->firstOrNew(['source' => $source, 'source_id' => $sourceId]);
        $hold->forceFill(['log_resource_id' => $resourceId, 'source' => $source, 'source_id' => $sourceId, ...$attributes]);
        if (! $hold->isDirty()) {
            return $hold;
        }
        if ($hold->exists) {
            $hold->revision++;
        }
        try {
            DB::transaction(fn () => $hold->save());
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23P01') {
                throw ValidationException::withMessages([$field => 'Someone booked this asset for part of that time a moment ago. Reload and choose another time or asset.']);
            }
            throw $e;
        }

        return $hold;
    }

    /** Moves the holds of these records to a status (completed, cancelled, active…). */
    public static function settle(string $source, string $sourceId, string $status, ?string $by = null, ?string $reason = null): void
    {
        $hold = AssetReservation::query()->where('source', $source)->where('source_id', $sourceId)->first();
        if ($hold === null || $hold->status === $status || in_array($hold->status, ['completed', 'cancelled', 'expired'], true)) {
            return;
        }
        $hold->forceFill([
            'status' => $status, 'revision' => $hold->revision + 1,
            ...($status === 'completed' ? ['completed_at' => now()] : []),
            ...($status === 'cancelled' ? ['cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => $reason] : []),
        ])->save();
    }

    /** Tentative holds past their hold time stop counting (logbook:operations). */
    public static function expireHolds(): int
    {
        return AssetReservation::query()->where('status', 'tentative')->where('hold_until', '<=', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }

    /**
     * The asset now: whether anything stops its use today, and what holds
     * it next. For the asset page.
     *
     * @return array{free: bool, reasons: list<string>, holds: list<array<string, mixed>>}
     */
    public static function summary(LogResource $resource, int $days = 30): array
    {
        $now = CarbonImmutable::now();
        $reasons = array_map(fn (array $c) => $c['reason'].($c['from'] !== null ? " ({$c['from']} to {$c['to']})" : ''),
            self::conflicts($resource, $now, $now->addMinute(), self::ANY));

        return ['free' => $reasons === [], 'reasons' => $reasons, 'holds' => self::timeline($resource, $now, $now->addDays($days))];
    }

    /**
     * Everything holding the asset in [from, to), for the asset page: holds,
     * blocking maintenance and standing safety restrictions.
     *
     * @return list<array<string, mixed>>
     */
    public static function timeline(LogResource $resource, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return self::window([$resource->id], $from, $to)[$resource->id] ?? [];
    }

    /**
     * The calendar's rows for many assets at once (ADR-0036 §10): per asset,
     * every hold, blocking maintenance period and standing restriction
     * meeting [from, to), oldest first. Rows carry who and which department
     * they are for, so redact() can hide details from those without reach.
     *
     * @param  list<string>  $resourceIds
     * @return array<string, list<array<string, mixed>>>
     */
    public static function window(array $resourceIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $now = CarbonImmutable::now();
        $rows = [];
        if ($resourceIds === []) {
            return $rows;
        }
        $holds = self::holding()->whereIn('log_resource_id', $resourceIds)->where('starts_at', '<', $to)->orderBy('starts_at')->get()
            ->filter(fn (AssetReservation $h) => self::overlaps($h, $from, $to, $now));
        $requests = AssetAllocation::query()->whereIn('id', $holds->where('source', 'request')->pluck('source_id'))->pluck('request_id', 'id');
        $rentals = RentalItem::query()->whereIn('id', $holds->where('source', 'rental')->pluck('source_id'))->pluck('agreement_id', 'id');
        foreach ($holds as $hold) {
            $inbound = self::isInboundWindow($hold);
            $link = match ($hold->source) {
                'request' => isset($requests[$hold->source_id]) ? "requests/{$requests[$hold->source_id]}" : null,
                'rental' => isset($rentals[$hold->source_id]) ? "rentals/{$rentals[$hold->source_id]}" : null,
                'trip' => 'trips',
                default => null,
            };
            $rows[$hold->log_resource_id][] = [
                'id' => $hold->id, 'kind' => $inbound ? 'hired_in' : $hold->source,
                'label' => $inbound ? 'Hired in' : AssetReservation::SOURCES[$hold->source],
                'status' => $hold->status, 'from' => $hold->starts_at->toIso8601String(), 'to' => self::effectiveEnd($hold, $now)->toIso8601String(),
                'overdue' => self::overdue($hold, $now), 'flag' => $hold->flag_reason, 'reference' => $hold->reference ?? self::label($hold), 'link' => $link,
                'forUserId' => $hold->for_user_id, 'operatorId' => $hold->operator_id, 'departmentId' => $hold->department_id, 'project' => $hold->project,
            ];
        }
        $blank = ['overdue' => false, 'flag' => null, 'forUserId' => null, 'operatorId' => null, 'departmentId' => null, 'project' => null];
        foreach (Maintenance::query()->whereIn('resource_id', $resourceIds)->whereIn('status', Maintenance::OPEN)->where('blocks_use', true)
            ->whereNotNull('planned_from')->where('planned_from', '<', $to)->where('planned_to', '>', $from)->get() as $work) {
            $rows[$work->resource_id][] = ['id' => $work->id, 'kind' => 'maintenance', 'label' => 'Planned maintenance', 'status' => $work->status,
                'from' => $work->planned_from?->toIso8601String() ?? '', 'to' => $work->planned_to?->toIso8601String() ?? '',
                'reference' => "{$work->reference} {$work->title}", 'link' => "maintenance/{$work->id}", ...$blank];
        }
        if ($to->gt($now)) {
            // Standing restrictions last until cleared: shown from now (or the window's start) to the window's end.
            $start = ($from->gt($now) ? $from : $now)->toIso8601String();
            foreach (LogException::query()->whereIn('resource_id', $resourceIds)->where('restriction', '!=', 'none')->whereNull('cleared_at')
                ->where('status', '!=', 'duplicate')->where(fn (Builder $q) => $q->where('restriction', 'out_of_service')->orWhere('severity', 'critical'))
                ->get(['id', 'resource_id', 'reference', 'title']) as $issue) {
                $rows[(string) $issue->resource_id][] = ['id' => $issue->id, 'kind' => 'restricted', 'label' => 'Restricted until cleared', 'status' => 'open',
                    'from' => $start, 'to' => $to->toIso8601String(), 'reference' => "{$issue->reference} {$issue->title}", 'link' => "exceptions/{$issue->id}", ...$blank];
            }
            foreach (Maintenance::query()->whereIn('resource_id', $resourceIds)->where('status', 'in_progress')->where('take_out_of_service', true)->get() as $work) {
                $rows[$work->resource_id][] = ['id' => $work->id, 'kind' => 'maintenance', 'label' => 'Under maintenance', 'status' => $work->status,
                    'from' => $start, 'to' => $to->toIso8601String(), 'reference' => "{$work->reference} {$work->title}", 'link' => "maintenance/{$work->id}", ...$blank];
            }
        }
        foreach ($rows as $id => $list) {
            usort($list, fn ($a, $b) => strcmp($a['from'], $b['from']));
            $rows[$id] = $list;
        }

        return $rows;
    }

    /**
     * Hides who and why from viewers without reach (ADR-0036 §10): they see
     * that the asset is taken, not by whom. Full detail for asset, rental,
     * booking and request managers; otherwise for their own holds and those
     * of departments they see requests for.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function redact(array $rows): array
    {
        $member = Member::current();
        $full = Gate::any(['logbook.assets.manage', Access::MANAGE, 'logbook.rentals.view', BookingPolicies::CONFIGURE, AssetRequests::APPROVE, AssetRequests::ALLOCATE]);
        $departments = $member->reach(AssetRequests::VIEW_DEPARTMENT);
        $wide = $member->can(AssetRequests::VIEW_DEPARTMENT) && $departments === null;

        return array_map(function (array $row) use ($full, $wide, $departments, $member) {
            $mine = in_array($member->id, [$row['forUserId'], $row['operatorId']], true);
            $department = $row['departmentId'] !== null && in_array($row['departmentId'], $departments ?? [], true);
            $public = in_array($row['kind'], ['maintenance', 'restricted'], true);
            unset($row['forUserId'], $row['operatorId'], $row['departmentId']);
            if ($full || $wide || $mine || $department || $public) {
                return $row;
            }

            return [...$row, 'kind' => 'busy', 'label' => 'Not available', 'reference' => null, 'link' => null, 'project' => null];
        }, $rows);
    }

    /**
     * A local day (and optional start time) as a UTC period: the whole day,
     * or from the time to the end of the day.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function day(string $date, ?string $time = null): array
    {
        $tz = self::tz();
        $start = CarbonImmutable::parse($date.' '.($time ?? '00:00'), $tz);

        return [$start->utc(), CarbonImmutable::parse($date, $tz)->addDay()->utc()];
    }

    /** A local date and time from a form (workspace time) as UTC; null when it is not one. */
    public static function moment(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) {
            return null;
        }

        return CarbonImmutable::parse($value, self::tz())->utc();
    }

    /**
     * The bookings, hires and trips a period of downtime would fall on: the
     * ones to reschedule or move to another asset. Hire-in windows are not
     * bookings and are left out.
     *
     * @return list<array{id: string, source: string, label: string, from: string, to: string}>
     */
    public static function affected(string $resourceId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $now = CarbonImmutable::now();

        return array_values(self::holding()->where('log_resource_id', $resourceId)->orderBy('starts_at')->get()
            ->filter(fn (AssetReservation $h) => ! self::isInboundWindow($h) && self::overlaps($h, $from, $to, $now))
            ->map(fn (AssetReservation $h) => [
                'id' => (string) $h->id, 'source' => $h->source, 'label' => $h->reference ?? self::label($h),
                'from' => self::local($h->starts_at), 'to' => self::local(self::effectiveEnd($h, $now)),
            ])->all());
    }

    /**
     * Flags the asset's coming bookings that a restriction, maintenance or
     * lifecycle change now falls on, and clears flags that no longer apply
     * (ADR-0036 phase 4). Bookings are never cancelled: whoever they are for,
     * their responsible manager and the people who arrange them are told.
     * Returns how many bookings were newly flagged.
     */
    public static function recheck(string $resourceId, ?string $actorId = null): int
    {
        $resource = LogResource::query()->find($resourceId);
        if ($resource === null) {
            return 0;
        }
        $now = CarbonImmutable::now();
        $flagged = 0;
        $holds = AssetReservation::query()->where('log_resource_id', $resourceId)->whereIn('status', ['tentative', 'confirmed'])
            ->where('ends_at', '>', $now)->get();
        foreach ($holds as $hold) {
            if (self::isInboundWindow($hold)) {
                continue;
            }
            $purpose = match ($hold->source) {
                'rental' => self::OUTBOUND,
                'trip' => self::TRIP,
                default => self::INTERNAL,
            };
            $from = $hold->starts_at->gt($now) ? $hold->starts_at : $now;
            $blocking = array_values(array_filter(
                self::conflicts($resource, $from, $hold->ends_at, $purpose, [(string) $hold->id]),
                fn (array $c) => in_array($c['kind'], ['lifecycle', 'safety', 'maintenance'], true),
            ));
            if ($blocking !== []) {
                $reason = mb_substr(implode(' ', array_column($blocking, 'reason')), 0, 500);
                if ($hold->flag_reason !== $reason) {
                    $hold->forceFill(['flagged_at' => $now, 'flag_reason' => $reason])->save();
                    Notifications::later(self::class, 'notifyFlagged', [(string) $hold->id, $actorId]);
                    $flagged++;
                }
            } elseif ($hold->flagged_at !== null) {
                $hold->forceFill(['flagged_at' => null, 'flag_reason' => null])->save();
            }
        }

        return $flagged;
    }

    /** Re-checks every flagged booking (logbook:operations): flags clear once the cause is gone. */
    public static function recheckFlagged(): int
    {
        $count = 0;
        foreach (AssetReservation::query()->whereNotNull('flagged_at')->distinct()->pluck('log_resource_id') as $resourceId) {
            $count += self::recheck((string) $resourceId);
        }

        return $count;
    }

    public static function notifyFlagged(string $holdId, ?string $actorId): void
    {
        $hold = AssetReservation::query()->with('resource:id,code,name')->find($holdId);
        if ($hold === null || $hold->flagged_at === null) {
            return;
        }
        $arrangers = match ($hold->source) {
            'request' => Notifications::holders(AssetRequests::ALLOCATE),
            'rental' => Notifications::holders('logbook.rentals.manage'),
            default => [],
        };
        $link = match ($hold->source) {
            'request' => ($request = AssetAllocation::query()->whereKey($hold->source_id)->value('request_id')) !== null ? "requests/{$request}" : 'resources/calendar',
            'rental' => ($agreement = RentalItem::query()->whereKey($hold->source_id)->value('agreement_id')) !== null ? "rentals/{$agreement}" : 'resources/calendar',
            'trip' => 'trips',
            default => 'resources/calendar',
        };
        $recipients = array_unique(array_filter(array_map(fn ($v) => $v === null ? null : (string) $v,
            [$hold->for_user_id, $hold->operator_id, $hold->responsible_id, $hold->created_by, ...$arrangers])));
        foreach ($recipients as $userId) {
            if ($userId === $actorId) {
                continue;
            }
            Notifications::tell($userId, [
                'category' => 'asset', 'event' => 'booking.affected',
                'title' => $hold->resource->label().': a booking is affected',
                'body' => self::local($hold->starts_at).' to '.self::local($hold->ends_at).' · '.$hold->flag_reason.' The booking is kept: move it to another asset or reschedule.',
                'subject_type' => 'asset_reservation', 'subject_id' => $hold->id, 'link' => $link,
                'dedupe' => 'hold:'.$hold->id.':flag:'.md5((string) $hold->flag_reason), 'email' => true,
            ], null, $actorId);
        }
    }

    public static function local(CarbonImmutable $at): string
    {
        return $at->setTimezone(self::tz())->format('Y-m-d H:i');
    }

    private const SOURCE_REASONS = [
        'request' => 'Booked internally', 'rental' => 'Hired out', 'trip' => 'Planned on a vehicle trip', 'manual' => 'Held',
    ];

    /** @return Builder<AssetReservation> */
    private static function holding(): Builder
    {
        return AssetReservation::query()->where(fn (Builder $q) => $q->whereIn('status', ['confirmed', 'active'])
            ->orWhere(fn (Builder $q) => $q->where('status', 'tentative')->where('hold_until', '>', now())));
    }

    private static function overlaps(AssetReservation $hold, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): bool
    {
        // Not returned by its end: it holds the asset from its start on, with no end.
        return $hold->starts_at->lt($to) && (self::overdue($hold, $now) || $hold->ends_at->gt($from));
    }

    private static function overdue(AssetReservation $hold, CarbonImmutable $now): bool
    {
        return $hold->status === 'active' && $hold->ends_at->lt($now);
    }

    /** For display: an overdue hold runs until now. */
    private static function effectiveEnd(AssetReservation $hold, CarbonImmutable $now): CarbonImmutable
    {
        return $hold->status === 'active' && $hold->ends_at->lt($now) ? $now : $hold->ends_at;
    }

    /** An inbound hire: the window the asset is ours, not a booking of it. */
    private static function isInboundWindow(AssetReservation $hold): bool
    {
        return $hold->source === 'rental' && ! $hold->exclusive;
    }

    private static function label(AssetReservation $hold): string
    {
        return $hold->purpose ?? AssetReservation::SOURCES[$hold->source];
    }

    private static function tz(): string
    {
        return Workspace::current()->timezone ?? 'UTC';
    }
}
