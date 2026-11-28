<?php

namespace App\Logbook;

use App\Http\Controllers\CheckoutController;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\BookingPolicy;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bookings on the phone (ADR-0036 phase 5): browse bookable assets with
 * their availability, request one, follow my requests and bookings,
 * confirm a release, and the check-out desk (release and check-in by a
 * scanned label). Every write goes through AssetRequests and
 * AssetCheckouts, so the phone obeys the same rules as the web; it
 * carries a key, so a resend after a lost reply finds the same record.
 * Availability is read online only: the phone never decides it.
 */
final class BookingPhone
{
    /** How early before a booking starts its asset may be released (as AssetCheckouts). */
    private const EARLY_MINUTES = 240;

    /**
     * What the Bookings screen shows, cached on the phone to read offline.
     *
     * @return array<string, mixed>
     */
    public static function overview(User $me): array
    {
        $member = Member::current();
        $manages = AssetCheckouts::manages($member);
        $requests = AssetRequest::query()->where('requested_by', $me->id)
            ->where(fn ($q) => $q->whereNotIn('status', ['closed', 'rejected', 'cancelled'])->orWhere('updated_at', '>=', now()->subDays(14)))
            ->with(['lines.resource:id,code,name', 'lines.category:id,name', 'allocations.resource:id,code,name'])
            ->orderByDesc('starts_at')->limit(30)->get();
        $mine = AssetCheckout::query()->whereIn('status', AssetCheckout::OPEN)->where('holder_id', $me->id)->with('resource:id,code,name')
            ->orderBy('due_at')->get();

        return [
            'can' => ['request' => AssetRequests::creates($member), 'desk' => $manages],
            'categories' => self::categories(),
            'requests' => array_values($requests->map(fn (AssetRequest $r) => self::request($r))->all()),
            'checkouts' => array_values($mine->map(fn (AssetCheckout $c) => self::checkout($c, $me))->all()),
            'desk' => $manages ? self::desk($me) : null,
        ];
    }

    /**
     * Assets that are booked internally under their rule, and whether each
     * is free over [from, to). Details of other people's holds are not
     * shown: only why, in general words, unless the member sees bookings.
     *
     * @return list<array<string, mixed>>
     */
    public static function bookable(?string $categoryId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $policies = BookingPolicy::query()->get();
        $byAsset = $policies->whereNotNull('log_resource_id')->keyBy('log_resource_id');
        $byCategory = $policies->whereNotNull('category_id')->keyBy('category_id');
        $detailed = AssetAvailability::views() || BookingReports::wide();

        return array_values(LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired', 'decommissioned'])
            ->when($categoryId !== null, fn ($q) => $q->where('category_id', $categoryId))
            ->with(['location.parent', 'category:id,name'])->orderBy('code')->limit(300)->get()
            ->filter(function (LogResource $r) use ($byAsset, $byCategory) {
                $policy = $byAsset->get($r->id) ?? ($r->category_id !== null ? $byCategory->get($r->category_id) : null);

                return $policy !== null && in_array($policy->usage, BookingPolicy::INTERNAL, true);
            })
            ->take(100)
            ->map(function (LogResource $r) use ($from, $to, $detailed, $byAsset, $byCategory) {
                $conflicts = AssetAvailability::conflicts($r, $from, $to, AssetAvailability::INTERNAL);
                $policy = $byAsset->get($r->id) ?? $byCategory->get((string) $r->category_id);

                return [
                    'id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'label' => $r->label(), 'type' => $r->type,
                    'category' => $r->category?->name, 'location' => $r->location?->path(), 'condition' => $r->condition,
                    'free' => $conflicts === [], 'approval' => (bool) $policy?->approval_required,
                    'busy' => array_values(array_unique(array_map(fn (array $c) => $detailed ? $c['reason'].($c['from'] !== null ? " ({$c['from']} to {$c['to']})" : '') : self::general($c['kind']), $conflicts))),
                ];
            })->values()->all());
    }

    /**
     * A request sent from the phone: saved and sent in one step, or nothing
     * (a refusal leaves no draft behind). The same key returns the same
     * request.
     *
     * @param  array<string, mixed>  $data  key, purpose, project, destination, starts_at, ends_at, priority, requirements,
     *                                      operator_needed, lines: [{resource_id|category_id, quantity, note}]
     */
    public static function send(array $data, User $by): AssetRequest
    {
        $key = is_string($data['key'] ?? null) ? $data['key'] : null;
        if ($key !== null && ($done = AssetRequest::query()->where('client_key', $key)->first()) !== null) {
            return $done;
        }
        try {
            return DB::transaction(function () use ($data, $by, $key) {
                $made = AssetRequests::save(null, $data, $by);
                if ($key !== null) {
                    $made->forceFill(['client_key' => $key])->save();
                }

                return AssetRequests::submit($made, $by);
            });
        } catch (UniqueConstraintViolationException) {
            return AssetRequest::query()->where('client_key', $key)->firstOrFail();
        }
    }

    /**
     * The booking side of a scanned asset: the booking ready to release
     * (for the desk), the open check-out (to confirm or check in).
     *
     * @return array<string, mixed>
     */
    public static function forAsset(LogResource $r, User $me): array
    {
        $manages = AssetCheckouts::manages();
        $open = AssetCheckout::query()->where('log_resource_id', $r->id)->whereIn('status', AssetCheckout::OPEN)->with('resource:id,code,name')->first();
        $visible = $open !== null && ($open->holder_id === $me->id || $manages);
        $ready = $manages && $open === null ? self::readyFor([$r->id])->first() : null;

        return [
            'checkout' => $visible ? self::checkout($open, $me) : null,
            'release' => $ready !== null ? self::release($ready) : null,
            'canRequest' => AssetRequests::creates() && ($policy = BookingPolicies::for($r)) !== null && in_array($policy->usage, BookingPolicy::INTERNAL, true),
        ];
    }

    // ---- Presenters ----

    /** @return array<string, mixed> */
    public static function request(AssetRequest $r): array
    {
        return [
            'id' => $r->id, 'reference' => $r->reference, 'status' => $r->status, 'statusLabel' => AssetRequest::STATUSES[$r->status] ?? $r->status,
            'purpose' => $r->purpose, 'project' => $r->project,
            'from' => AssetAvailability::local($r->starts_at->toImmutable()), 'to' => AssetAvailability::local($r->ends_at->toImmutable()),
            'question' => $r->status === 'needs_info' ? $r->info_requested : null,
            'note' => in_array($r->status, ['rejected', 'approved'], true) ? $r->decision_note : null,
            'lines' => array_values($r->lines->map(fn ($l) => $l->resource !== null ? $l->resource->label() : "{$l->quantity} × ".($l->category->name ?? 'asset'))->all()),
            'assets' => array_values($r->allocations->where('status', 'active')->map(fn (AssetAllocation $a) => $a->resource->label())->all()),
        ];
    }

    /** @return array<string, mixed> */
    public static function checkout(AssetCheckout $c, User $me): array
    {
        $manages = AssetCheckouts::manages();

        return [
            'id' => $c->id, 'reference' => $c->reference, 'status' => $c->status, 'statusLabel' => AssetCheckout::STATUSES[$c->status],
            'resourceId' => $c->log_resource_id, 'asset' => $c->resource->label(),
            'holder' => $c->holder_id !== null ? Tasks::name($c->holder_id) : ($c->party_name ?? 'Rental party'), 'mine' => $c->holder_id === $me->id,
            'releasedAt' => AssetAvailability::local($c->released_at->toImmutable()), 'dueAt' => AssetAvailability::local($c->due_at->toImmutable()),
            'overdue' => $c->overdue(), 'rental' => $c->rental_item_id !== null,
            'measure' => $c->reading_measure, 'openingReading' => $c->opening_reading, 'openingCondition' => $c->opening_condition,
            'accessories' => array_values(array_map(fn (array $a) => $a['name'], array_filter($c->accessories_out ?? [], fn (array $a) => $a['present']))),
            'needsReturnSheet' => ($policy = BookingPolicies::for($c->resource)) !== null && $policy->return_sheet_id !== null,
            'can' => [
                'confirm' => $c->status === 'pending' && $c->holder_id === $me->id,
                'decline' => $c->status === 'pending' && ($c->holder_id === $me->id || $manages),
                'receive' => $c->status === 'out' && $c->rental_item_id === null && $manages,
            ],
        ];
    }

    // ---- Internals ----

    /** @return array<string, mixed> */
    private static function desk(User $me): array
    {
        $now = CarbonImmutable::now();
        $out = AssetCheckout::query()->whereIn('status', AssetCheckout::OPEN)->whereNull('rental_item_id')->with('resource:id,code,name')
            ->orderBy('due_at')->limit(50)->get();

        return [
            'ready' => array_values(self::readyFor(null)->map(fn (AssetAllocation $a) => self::release($a))->all()),
            'out' => array_values($out->map(fn (AssetCheckout $c) => self::checkout($c, $me))->all()),
            'overdue' => $out->filter(fn (AssetCheckout $c) => $c->status === 'out' && $c->due_at->lt($now))->count(),
        ];
    }

    /**
     * Allocations whose confirmed booking may be released now, without an
     * open check-out of their asset.
     *
     * @param  list<string>|null  $resourceIds
     * @return Collection<int, AssetAllocation>
     */
    private static function readyFor(?array $resourceIds): Collection
    {
        $now = CarbonImmutable::now();
        $holds = AssetReservation::query()->where('source', 'request')->where('status', 'confirmed')
            ->where('starts_at', '<=', $now->addMinutes(self::EARLY_MINUTES))->where('ends_at', '>', $now)
            ->when($resourceIds !== null, fn ($q) => $q->whereIn('log_resource_id', $resourceIds))
            ->orderBy('starts_at')->limit(50)->pluck('id');
        $busy = AssetCheckout::query()->whereIn('status', AssetCheckout::OPEN)->pluck('log_resource_id')->all();

        return AssetAllocation::query()->where('status', 'active')->whereIn('reservation_id', $holds)
            ->whereNotIn('log_resource_id', $busy)->with(['resource', 'reservation'])->get()
            ->sortBy(fn (AssetAllocation $a) => $a->reservation->starts_at)->values();
    }

    /** @return array<string, mixed> */
    private static function release(AssetAllocation $a): array
    {
        $request = AssetRequest::query()->findOrFail($a->request_id);

        return [
            'allocationId' => $a->id, 'request' => $request->reference, 'purpose' => $request->purpose,
            'resourceId' => $a->log_resource_id, 'asset' => $a->resource->label(),
            'for' => Tasks::name($a->operator_id ?? $request->requested_by),
            'from' => AssetAvailability::local($a->reservation->starts_at->toImmutable()), 'to' => AssetAvailability::local($a->reservation->ends_at->toImmutable()),
            'hints' => CheckoutController::releaseHints($a->resource),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private static function categories(): array
    {
        $ids = BookingPolicy::query()->whereNotNull('category_id')->whereIn('usage', BookingPolicy::INTERNAL)->pluck('category_id')->all();

        return array_values(ResourceCategory::query()->whereIn('id', $ids)->orderBy('sort')->get(['id', 'name'])
            ->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->all());
    }

    private static function general(string $kind): string
    {
        return match ($kind) {
            'safety' => 'Restricted for safety',
            'maintenance' => 'Under maintenance',
            'lifecycle' => 'Not in use',
            'policy' => 'Not booked internally',
            'rental' => 'Hired out',
            default => 'Booked',
        };
    }

    /**
     * A period from the phone (workspace time), refused when it is not one.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function period(mixed $from, mixed $to): array
    {
        $a = AssetAvailability::moment($from);
        $b = AssetAvailability::moment($to);
        if ($a === null || $b === null || $b->lte($a)) {
            throw ValidationException::withMessages(['to' => 'Give a start and a later return.']);
        }

        return [$a, $b];
    }
}
