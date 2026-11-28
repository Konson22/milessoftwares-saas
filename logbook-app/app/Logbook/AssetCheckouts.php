<?php

namespace App\Logbook;

use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\MeterEvent;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The shared release and return of an asset (ADR-0036 phase 3).
 *
 * - Release: a holder of checkouts.manage (or an asset manager) releases a
 *   confirmed booking's asset with its condition, the meter reading (never
 *   below what the asset last read unless a meter event says why), the
 *   accessories checklist and the check-out inspection the rule asks for.
 * - Confirmation: custody moves only when the receiver confirms. Until
 *   then the release is pending; the receiver may decline it with a reason.
 *   On confirmation the hold becomes active and, when the rule gives
 *   temporary custody, the receiver gets a usage assignment for the days.
 *   The permanent custodian stays accountable (as for rentals, D-R1).
 * - Return: condition, closing reading (not below the opening unless a meter
 *   event in between), accessories back, the return inspection, and an
 *   outcome. Damage, missing accessories or loss raise an issue on the
 *   asset, linked by reference. The hold completes; the request closes when
 *   nothing is left.
 * - Overdue: a check-out past its due time keeps holding the asset (A8).
 *   logbook:operations tells the holder and the rule's manager once, tells
 *   the people whose bookings it touches, and escalates to allocators after
 *   a day. It never cancels anything.
 */
final class AssetCheckouts
{
    public const MANAGE = 'logbook.checkouts.manage';

    private const OPEN_STATUSES = AssetCheckout::OPEN;

    /** How early before its booking starts an asset may be released. */
    private const EARLY_MINUTES = 240;

    /** How long overdue before allocators are told. */
    private const ESCALATE_AFTER_HOURS = 24;

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::MANAGE) || $member->can('logbook.assets.manage') || $member->can(Access::MANAGE);
    }

    /**
     * Releases the asset of an allocation to its operator, or else to the
     * requester.
     *
     * @param  array<string, mixed>  $data  condition, reading_measure, opening_reading, accessories [{name, present}],
     *                                      entry_id, note, key, holder_id
     */
    public static function release(AssetAllocation $allocation, array $data, User $by): AssetCheckout
    {
        abort_unless(self::manages(), 403, 'You do not check assets out here.');
        $key = self::key($data['key'] ?? null);
        if ($key !== null && ($done = AssetCheckout::query()->where('release_key', $key)->first()) !== null) {
            return $done;
        }

        return DB::transaction(function () use ($allocation, $data, $by, $key) {
            $allocation = AssetAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $request = AssetRequest::query()->findOrFail($allocation->request_id);
            $resource = LogResource::query()->whereKey($allocation->log_resource_id)->lockForUpdate()->firstOrFail();
            $hold = AssetReservation::query()->whereKey($allocation->reservation_id)->lockForUpdate()->first();
            if ($allocation->status !== 'active' || $hold === null || $hold->status !== 'confirmed') {
                throw ValidationException::withMessages(['checkout' => 'Only a confirmed booking is checked out.']);
            }
            $now = CarbonImmutable::now();
            if ($hold->starts_at->subMinutes(self::EARLY_MINUTES)->gt($now)) {
                throw ValidationException::withMessages(['checkout' => 'It is checked out from '.AssetAvailability::local($hold->starts_at->subMinutes(self::EARLY_MINUTES)).'.']);
            }
            if ($hold->ends_at->lte($now)) {
                throw ValidationException::withMessages(['checkout' => 'The booking is over: extend it or book again.']);
            }
            if (AssetCheckout::query()->where('log_resource_id', $resource->id)->whereIn('status', AssetCheckout::OPEN)->exists()) {
                throw ValidationException::withMessages(['checkout' => "{$resource->label()} is still checked out to someone else."]);
            }
            // Nothing new may stop its use since it was booked: safety, maintenance, lifecycle.
            $blocking = array_values(array_filter(
                AssetAvailability::conflicts($resource, $now, $hold->ends_at, AssetAvailability::INTERNAL, [$hold->id]),
                fn (array $c) => in_array($c['kind'], ['lifecycle', 'safety', 'maintenance'], true),
            ));
            if ($blocking !== []) {
                throw ValidationException::withMessages(['checkout' => "{$resource->label()}: ".implode(' ', array_column($blocking, 'reason'))]);
            }
            $policy = BookingPolicies::for($resource);
            $holder = self::holderFor($data['holder_id'] ?? null, $allocation, $request);
            $condition = self::condition($data['condition'] ?? null);
            [$measure, $reading] = self::reading($data, 'opening_reading');
            if ($measure === null && ($known = self::knownMeasure($resource)) !== null) {
                throw ValidationException::withMessages(['opening_reading' => 'Give the '.self::unit($known).' reading: this asset records it.']);
            }
            if ($measure !== null && $reading !== null) {
                $last = self::lastReading($resource->id, $measure);
                if ($last !== null && $reading < $last) {
                    throw ValidationException::withMessages(['opening_reading' => "It is below the last {$last} recorded. If the meter was replaced, reset or corrected, record that on the asset first."]);
                }
            }
            $accessories = self::accessories($data['accessories'] ?? null, $policy !== null ? ($policy->accessories ?? []) : [], 'accessories');
            $entry = self::entry($data['entry_id'] ?? null);
            if ($policy?->checkout_sheet_id !== null && $entry === null) {
                throw ValidationException::withMessages(['entry_id' => 'Its booking rule asks for the check-out inspection: submit it and choose it here.']);
            }
            $checkout = AssetCheckout::query()->create([
                'reference' => References::next(References::CHECKOUTS['sequence'], References::CHECKOUTS['prefix']),
                'log_resource_id' => $resource->id, 'reservation_id' => $hold->id, 'request_id' => $request->id, 'allocation_id' => $allocation->id,
                'holder_id' => $holder, 'released_by' => $by->id, 'released_at' => $now, 'due_at' => $hold->ends_at,
                'reading_measure' => $measure, 'opening_reading' => $reading, 'opening_condition' => $condition,
                'accessories_out' => $accessories, 'checkout_entry_id' => $entry, 'release_note' => self::text($data['note'] ?? null),
                'release_key' => $key,
            ]);
            if ($condition !== $resource->condition) {
                $resource->forceFill(['condition' => $condition])->save();
            }
            $details = ['checkout' => $checkout->reference, 'to' => Tasks::name($holder), 'condition' => LogResource::CONDITIONS[$condition],
                'reading' => $reading !== null ? "{$reading} ".self::unit($measure) : null, 'missing' => self::missing($accessories) ?: null];
            AuditTrail::record('request.checked_out', $request, $by, ['asset' => $resource->label(), ...$details]);
            AuditTrail::record('resource.checked_out', $resource, $by, [...$details, 'request' => $request->reference]);
            // Releasing to oneself needs no second confirmation.
            if ($holder === $by->id) {
                self::start($checkout, $by);
            } else {
                Notifications::later(self::class, 'notify', [$checkout->id, $by->id, 'checkout.pending']);
            }

            return $checkout;
        });
    }

    /** The receiver confirms taking the asset: custody moves now. */
    public static function confirm(AssetCheckout $checkout, User $by): AssetCheckout
    {
        return DB::transaction(function () use ($checkout, $by) {
            $checkout = self::lock($checkout, ['pending']);
            abort_unless($checkout->holder_id === $by->id, 403, 'Only the person receiving it confirms.');
            self::start($checkout, $by);

            return $checkout;
        });
    }

    /** The receiver refuses the release (wrong asset, bad state): the booking stays confirmed. */
    public static function decline(AssetCheckout $checkout, ?string $reason, User $by): AssetCheckout
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['reason' => 'Say why you do not take it.']);

        return DB::transaction(function () use ($checkout, $reason, $by) {
            $checkout = self::lock($checkout, ['pending']);
            abort_unless($checkout->holder_id === $by->id || self::manages(), 403, 'Only the receiver declines it.');
            $checkout->forceFill(['status' => 'cancelled', 'decline_reason' => $reason, 'revision' => $checkout->revision + 1])->save();
            $resource = LogResource::query()->findOrFail($checkout->log_resource_id);
            self::audit($checkout, 'checkout_declined', $by, ['asset' => $resource->label(), 'reason' => $reason]);
            Notifications::later(self::class, 'notify', [$checkout->id, $by->id, 'checkout.declined']);

            return $checkout;
        });
    }

    /**
     * Receives the asset back, or records it lost.
     *
     * @param  array<string, mixed>  $data  condition, closing_reading, accessories [{name, present}], entry_id, outcome,
     *                                      note, key, damage {title, description, severity, restriction}
     */
    public static function receive(AssetCheckout $checkout, array $data, User $by): AssetCheckout
    {
        abort_unless(self::manages(), 403, 'You do not check assets in here.');
        $key = self::key($data['key'] ?? null);
        if ($key !== null && ($done = AssetCheckout::query()->where('return_key', $key)->first()) !== null) {
            return $done;
        }

        return DB::transaction(function () use ($checkout, $data, $by, $key) {
            $checkout = self::lock($checkout, ['out']);
            $resource = LogResource::query()->whereKey($checkout->log_resource_id)->lockForUpdate()->firstOrFail();
            $policy = BookingPolicies::for($resource);
            $outcome = is_string($data['outcome'] ?? null) && array_key_exists($data['outcome'], AssetCheckout::OUTCOMES) ? $data['outcome'] : null;
            if ($outcome === null) {
                throw ValidationException::withMessages(['outcome' => 'Say how it came back.']);
            }
            $now = CarbonImmutable::now();
            $lost = $outcome === 'lost';
            $condition = $lost ? null : self::condition($data['condition'] ?? null);
            $closing = null;
            if (! $lost && $checkout->reading_measure !== null) {
                $value = $data['closing_reading'] ?? null;
                if (! is_numeric($value) || (float) $value < 0) {
                    throw ValidationException::withMessages(['closing_reading' => 'Give the '.self::unit($checkout->reading_measure).' reading on return.']);
                }
                $closing = round((float) $value, 2);
                $changed = MeterEvent::query()->where('log_resource_id', $resource->id)->where('measure', $checkout->reading_measure)
                    ->whereBetween('occurred_at', [$checkout->released_at, $now])->exists();
                if ($closing < (float) $checkout->opening_reading && ! $changed) {
                    throw ValidationException::withMessages(['closing_reading' => "It is below the opening reading ({$checkout->opening_reading}). If the meter was replaced, reset or corrected, record that on the asset first."]);
                }
            }
            $expected = array_map(fn (array $a) => $a['name'], array_values(array_filter($checkout->accessories_out ?? [], fn (array $a) => $a['present'])));
            $back = $lost ? null : self::accessories($data['accessories'] ?? null, $expected, 'accessories');
            $missing = $back !== null ? self::missing($back) : [];
            if ($missing !== [] && $outcome === 'good') {
                $outcome = 'incomplete';
            }
            $entry = $lost ? null : self::entry($data['entry_id'] ?? null);
            if (! $lost && $policy?->return_sheet_id !== null && $entry === null) {
                throw ValidationException::withMessages(['entry_id' => 'Its booking rule asks for the return inspection: submit it and choose it here.']);
            }
            $note = self::text($data['note'] ?? null);
            if (in_array($outcome, ['damaged', 'lost', 'needs_attention'], true) && $note === null && self::text(is_array($data['damage'] ?? null) ? ($data['damage']['title'] ?? null) : null) === null) {
                throw ValidationException::withMessages(['note' => 'Say what is wrong.']);
            }
            $issue = self::raiseFromReturn($checkout, $resource, $outcome, $missing, $note, is_array($data['damage'] ?? null) ? $data['damage'] : [], $by);
            $checkout->forceFill([
                'status' => $lost ? 'lost' : 'returned', 'returned_at' => $now, 'received_by' => $by->id, 'outcome' => $outcome,
                'return_condition' => $condition, 'closing_reading' => $closing, 'accessories_back' => $back, 'return_entry_id' => $entry,
                'return_note' => $note, 'issue_id' => $issue?->id, 'return_key' => $key, 'revision' => $checkout->revision + 1,
            ])->save();
            if ($condition !== null && $condition !== $resource->condition) {
                $resource->forceFill(['condition' => $condition])->save();
            }
            self::endAssignment($checkout, $by);
            AssetAvailability::settle('request', (string) $checkout->allocation_id, 'completed');
            $late = $now->gt($checkout->due_at);
            self::audit($checkout, $lost ? 'checked_lost' : 'checked_in', $by, [
                'asset' => $resource->label(), 'outcome' => AssetCheckout::OUTCOMES[$outcome],
                'condition' => $condition !== null ? LogResource::CONDITIONS[$condition] : null,
                'reading' => $closing !== null ? "{$closing} ".self::unit($checkout->reading_measure) : null,
                'missing' => $missing ?: null, 'late' => $late ? 'due '.AssetAvailability::local($checkout->due_at) : null, 'issue' => $issue?->reference,
            ]);
            if ($checkout->request_id !== null && ($request = AssetRequest::query()->find($checkout->request_id)) !== null) {
                AssetRequests::closeIfDone($request);
            }
            Notifications::later(self::class, 'notify', [$checkout->id, $by->id, $lost ? 'checkout.lost' : 'checkout.returned']);

            return $checkout;
        });
    }

    // ---- Rentals (phase 4) ----

    /**
     * Keeps the check-out record of an outbound rental item in line with
     * its handover and return (RentalHandovers stays the workflow; this
     * is the shared register: what is out, readings, outcome). Hired-in
     * assets are not checked out: they are ours to use inside the window.
     */
    public static function mirrorRental(RentalAgreement $agreement, RentalItem $item, ?User $by = null): void
    {
        if ($agreement->direction !== 'outbound' || $item->handed_over_at === null) {
            return;
        }
        $hold = AssetReservation::query()->where('source', 'rental')->where('source_id', $item->id)->first();
        if ($hold === null) {
            return;
        }
        $returned = $item->returned_at !== null;
        $issue = $returned ? LogException::query()->where('rental_agreement_id', $agreement->id)->where('resource_id', $item->log_resource_id)
            ->where('created_at', '>=', $item->returned_at->subMinutes(5))->latest('created_at')->first() : null;
        $fields = [
            'status' => $returned ? 'returned' : 'out', 'holder_id' => null,
            'party_name' => RentalParty::query()->whereKey($agreement->party_id)->value('name'),
            'released_by' => $item->handed_over_by ?? $by->id ?? $agreement->created_by,
            'released_at' => $item->handed_over_at, 'confirmed_at' => $item->handed_over_at, 'due_at' => $agreement->ends_at,
            'reading_measure' => $item->reading_measure, 'opening_reading' => $item->opening_reading, 'closing_reading' => $item->closing_reading,
            'opening_condition' => $item->handover_condition ?? 'good', 'return_condition' => $item->return_condition,
            'checkout_entry_id' => $item->handover_entry_id, 'return_entry_id' => $item->return_entry_id,
            'release_note' => $item->handover_note, 'return_note' => $item->return_note,
            'returned_at' => $item->returned_at, 'received_by' => $item->returned_by,
            'outcome' => $returned ? ($issue !== null ? 'damaged' : 'good') : null, 'issue_id' => $issue?->id,
        ];
        $checkout = AssetCheckout::query()->where('rental_item_id', $item->id)->first();
        if ($checkout === null) {
            AssetCheckout::query()->create([
                ...$fields, 'reference' => References::next(References::CHECKOUTS['sequence'], References::CHECKOUTS['prefix']),
                'log_resource_id' => $item->log_resource_id, 'reservation_id' => $hold->id, 'rental_item_id' => $item->id,
            ]);

            return;
        }
        $checkout->forceFill($fields);
        if ($checkout->isDirty()) {
            $checkout->revision++;
            $checkout->save();
        }
    }

    /** An outbound handover is refused while the asset is checked out on something else. */
    public static function mustBeIn(string $resourceId, string $rentalItemId): void
    {
        $open = AssetCheckout::query()->where('log_resource_id', $resourceId)->whereIn('status', self::OPEN_STATUSES)
            ->where(fn ($q) => $q->whereNull('rental_item_id')->orWhere('rental_item_id', '!=', $rentalItemId))->first();
        if ($open !== null) {
            throw ValidationException::withMessages(['item' => "It is still checked out ({$open->reference}): check it in first."]);
        }
    }

    // ---- Overdue (logbook:operations) ----

    /**
     * Notices for check-outs past their due time: holder and responsible
     * manager once, the people whose bookings it touches, and allocators
     * after a day. Returns how many check-outs got a notice.
     */
    public static function overdue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $count = 0;
        foreach (AssetCheckout::query()->where('status', 'out')->whereNull('rental_item_id')->where('due_at', '<', $now)->get() as $checkout) {
            if ($checkout->overdue_notified_at === null) {
                $checkout->forceFill(['overdue_notified_at' => $now])->save();
                self::notify($checkout->id, null, 'checkout.overdue');
                self::notifyAffected($checkout, $now);
                $count++;
            } elseif ($checkout->escalated_at === null && $checkout->due_at->addHours(self::ESCALATE_AFTER_HOURS)->lt($now)) {
                $checkout->forceFill(['escalated_at' => $now])->save();
                self::notify($checkout->id, null, 'checkout.escalated');
                $count++;
            }
        }

        return $count;
    }

    /**
     * Bookings of the same asset that an overdue check-out runs into (they
     * start after it was due and before now plus a week): never cancelled,
     * only flagged to whoever they are for.
     *
     * @return list<AssetReservation>
     */
    public static function affected(AssetCheckout $checkout, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return array_values(AssetReservation::query()->where('log_resource_id', $checkout->log_resource_id)
            ->whereKeyNot($checkout->reservation_id)->whereIn('status', ['tentative', 'confirmed'])
            ->where('starts_at', '>=', $checkout->due_at)->where('starts_at', '<', $now->addDays(7))
            ->orderBy('starts_at')->get()->all());
    }

    public static function notify(string $checkoutId, ?string $actorId, string $event): void
    {
        $checkout = AssetCheckout::query()->with('resource:id,code,name')->find($checkoutId);
        if ($checkout === null) {
            return;
        }
        $label = $checkout->resource->label();
        $request = $checkout->request_id !== null ? AssetRequest::query()->find($checkout->request_id) : null;
        $manager = BookingPolicies::for($checkout->resource)?->manager_id;
        $recipients = match ($event) {
            'checkout.pending' => [$checkout->holder_id],
            'checkout.declined' => [$checkout->released_by, $manager],
            'checkout.overdue' => [$checkout->holder_id, $manager, $request?->requested_by],
            'checkout.escalated' => [$manager, ...Notifications::holders(AssetRequests::ALLOCATE), ...Notifications::holders(self::MANAGE)],
            'checkout.lost' => [$manager, $request?->requested_by, ...Notifications::holders(self::MANAGE)],
            default => [$request?->requested_by, $checkout->holder_id],
        };
        [$title, $body] = match ($event) {
            'checkout.pending' => ["{$label} released to you: confirm you took it", "{$checkout->reference} · due back ".AssetAvailability::local($checkout->due_at)],
            'checkout.declined' => ["{$checkout->reference}: {$label} not taken", (string) $checkout->decline_reason],
            'checkout.overdue' => ["{$label} is overdue", "{$checkout->reference} was due back ".AssetAvailability::local($checkout->due_at).' · held by '.Tasks::name($checkout->holder_id)],
            'checkout.escalated' => ["{$label} still not returned", "{$checkout->reference} was due back ".AssetAvailability::local($checkout->due_at).' · held by '.Tasks::name($checkout->holder_id)],
            'checkout.lost' => ["{$label} recorded lost", "{$checkout->reference} · ".($checkout->return_note ?? '')],
            default => ["{$label} returned", "{$checkout->reference} · ".AssetCheckout::OUTCOMES[$checkout->outcome ?? 'good']],
        };
        $link = $request !== null ? "requests/{$request->id}" : 'checkouts';
        foreach (array_unique(array_filter(array_map(fn ($v) => $v === null ? null : (string) $v, $recipients))) as $userId) {
            if ($userId === $actorId) {
                continue;
            }
            Notifications::tell($userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title, 'body' => $body,
                'subject_type' => 'asset_request', 'subject_id' => $request->id ?? $checkout->id, 'link' => $link,
                'dedupe' => "checkout:{$checkout->id}:{$event}", 'email' => in_array($event, ['checkout.overdue', 'checkout.escalated', 'checkout.lost'], true),
            ], null, $actorId);
        }
    }

    // ---- Internals ----

    private static function start(AssetCheckout $checkout, User $by): void
    {
        $checkout->forceFill(['status' => 'out', 'confirmed_at' => now(), 'revision' => $checkout->revision + 1])->save();
        AssetAvailability::settle('request', (string) $checkout->allocation_id, 'active');
        $resource = LogResource::query()->findOrFail($checkout->log_resource_id);
        $policy = BookingPolicies::for($resource);
        if ($policy?->temporary_custody) {
            $checkout->forceFill(['assignment_id' => self::assign($checkout, $resource, $by)])->save();
        }
        self::audit($checkout, 'checkout_confirmed', $by, ['asset' => $resource->label(), 'holder' => Tasks::name($checkout->holder_id)]);
    }

    /** A usage assignment (operator) for the days of the check-out, so assigned-only sheets accept the holder's entries. */
    private static function assign(AssetCheckout $checkout, LogResource $resource, User $by): ?string
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $from = CarbonImmutable::now()->setTimezone($tz)->toDateString();
        $to = $checkout->due_at->setTimezone($tz)->toDateString();
        $covered = ResourceAssignment::query()->where('log_resource_id', $resource->id)->where('role', 'operator')->where('user_id', $checkout->holder_id)
            ->whereNull('ended_at')->whereDate('starts_on', '<=', $from)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $to))->exists();
        if ($covered) {
            return null;
        }

        return ResourceAssignment::query()->create([
            'log_resource_id' => $resource->id, 'role' => 'operator', 'user_id' => $checkout->holder_id,
            'starts_on' => $from, 'ends_on' => $to, 'note' => "Checked out on {$checkout->reference}", 'created_by' => $by->id,
        ])->id;
    }

    private static function endAssignment(AssetCheckout $checkout, User $by): void
    {
        if ($checkout->assignment_id === null) {
            return;
        }
        $assignment = ResourceAssignment::query()->find($checkout->assignment_id);
        if ($assignment === null || $assignment->ended_at !== null) {
            return;
        }
        $today = CarbonImmutable::now()->setTimezone(Workspace::current()->timezone ?? 'UTC')->toDateString();
        $assignment->forceFill([
            'ends_on' => max($today, $assignment->starts_on->toDateString()), 'ended_at' => now(), 'ended_by' => $by->id,
        ])->save();
    }

    /**
     * An issue on the asset for a damaged, incomplete or lost return, or one
     * that needs attention, linked to the check-out by its reference. Loss
     * takes the asset out of service until someone clears it.
     *
     * @param  list<string>  $missing
     * @param  array<string, mixed>  $damage
     */
    private static function raiseFromReturn(AssetCheckout $checkout, LogResource $resource, string $outcome, array $missing, ?string $note, array $damage, User $by): ?LogException
    {
        if (! in_array($outcome, ['damaged', 'incomplete', 'lost', 'needs_attention'], true)) {
            return null;
        }
        $title = self::text($damage['title'] ?? null) ?? match ($outcome) {
            'lost' => "{$resource->label()} lost while checked out",
            'incomplete' => 'Accessories missing on return: '.implode(', ', $missing),
            'damaged' => "{$resource->label()} returned damaged",
            default => "{$resource->label()} needs attention after return",
        };
        $severity = is_string($damage['severity'] ?? null) ? $damage['severity'] : ($outcome === 'lost' ? 'high' : 'medium');
        $restriction = is_string($damage['restriction'] ?? null) ? $damage['restriction'] : ($outcome === 'lost' ? 'out_of_service' : 'none');

        return Exceptions::raiseOnAsset($resource, [
            'title' => $title, 'description' => trim(($damage['description'] ?? '').' '.($note ?? '')),
            'severity' => $severity, 'restriction' => $restriction, 'category' => match ($outcome) {
                'lost', 'incomplete' => 'missing', default => 'damage'
            },
        ], $by, null, $checkout->reference, $checkout->return_key);
    }

    private static function notifyAffected(AssetCheckout $checkout, CarbonImmutable $now): void
    {
        $label = LogResource::query()->findOrFail($checkout->log_resource_id)->label();
        foreach (self::affected($checkout, $now) as $hold) {
            if ($hold->for_user_id === null) {
                continue;
            }
            Notifications::tell($hold->for_user_id, [
                'category' => 'asset', 'event' => 'checkout.affected',
                'title' => "{$label} may not be back for your booking",
                'body' => 'It was due back '.AssetAvailability::local($checkout->due_at).'; your booking starts '.AssetAvailability::local($hold->starts_at).'. Your booking is kept.',
                'subject_type' => 'asset_reservation', 'subject_id' => $hold->id, 'link' => 'resources/calendar',
                'dedupe' => "checkout:{$checkout->id}:affected:{$hold->id}", 'email' => true,
            ], null, null);
        }
    }

    /** @param  array<string, mixed>  $details */
    private static function audit(AssetCheckout $checkout, string $action, User $by, array $details): void
    {
        $details = ['checkout' => $checkout->reference, ...$details];
        if ($checkout->request_id !== null && ($request = AssetRequest::query()->find($checkout->request_id)) !== null) {
            AuditTrail::record("request.{$action}", $request, $by, $details);
        }
        AuditTrail::record("resource.{$action}", LogResource::query()->findOrFail($checkout->log_resource_id), $by, $details);
    }

    /** @param  list<string>  $allowed */
    private static function lock(AssetCheckout $checkout, array $allowed): AssetCheckout
    {
        $locked = AssetCheckout::query()->whereKey($checkout->id)->lockForUpdate()->firstOrFail();
        if (! in_array($locked->status, $allowed, true)) {
            throw ValidationException::withMessages(['checkout' => 'It is '.strtolower(AssetCheckout::STATUSES[$locked->status]).': that is not possible now.']);
        }

        return $locked;
    }

    /** The operator, else the requester, unless another member is named. */
    private static function holderFor(mixed $given, AssetAllocation $allocation, AssetRequest $request): string
    {
        if (is_string($given) && $given !== '') {
            if (! in_array($given, array_filter([$allocation->operator_id, $request->requested_by]), true)) {
                throw ValidationException::withMessages(['holder_id' => 'It goes to the requester or the assigned operator.']);
            }

            return $given;
        }

        return $allocation->operator_id ?? $request->requested_by;
    }

    /** The measure the asset has a recorded reading for, if any (odometer first). */
    private static function knownMeasure(LogResource $resource): ?string
    {
        foreach (MeterEvent::MEASURES as $measure) {
            if (self::lastReading($resource->id, $measure) !== null) {
                return $measure;
            }
        }

        return null;
    }

    /**
     * The asset's latest reading: the meter history (entries, meter events)
     * or the last return recorded here, whichever is later.
     */
    public static function lastReading(string $resourceId, string $measure): ?float
    {
        $history = Fuel::currentReading($resourceId, $measure);
        $returned = AssetCheckout::query()->where('log_resource_id', $resourceId)->where('reading_measure', $measure)->whereNotNull('closing_reading')
            ->orderByDesc('returned_at')->first(['closing_reading', 'returned_at']);
        if ($returned === null) {
            return $history;
        }
        $event = Fuel::meterEventBefore($resourceId, $measure, CarbonImmutable::now());
        if ($event !== null && $returned->returned_at !== null && $event->occurred_at->gt($returned->returned_at)) {
            return $history;
        }

        return max($history ?? 0.0, (float) $returned->closing_reading);
    }

    /**
     * @param  list<string>  $expected
     * @return list<array{name: string, present: bool}>|null
     */
    private static function accessories(mixed $given, array $expected, string $field): ?array
    {
        if ($expected === []) {
            return null;
        }
        $marked = [];
        foreach (is_array($given) ? $given : [] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $marked[$row['name']] = filter_var($row['present'] ?? false, FILTER_VALIDATE_BOOL);
            }
        }
        $missingAnswer = array_values(array_diff($expected, array_keys($marked)));
        if ($missingAnswer !== []) {
            throw ValidationException::withMessages([$field => 'Check every accessory: '.implode(', ', $missingAnswer).'.']);
        }

        return array_map(fn (string $name) => ['name' => $name, 'present' => $marked[$name]], $expected);
    }

    /**
     * @param  list<array{name: string, present: bool}>|null  $rows
     * @return list<string>
     */
    private static function missing(?array $rows): array
    {
        return array_values(array_map(fn (array $r) => $r['name'], array_filter($rows ?? [], fn (array $r) => ! $r['present'])));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: float|null}
     */
    private static function reading(array $data, string $field): array
    {
        $measure = is_string($data['reading_measure'] ?? null) && $data['reading_measure'] !== '' ? $data['reading_measure'] : null;
        if ($measure === null) {
            return [null, null];
        }
        if (! in_array($measure, MeterEvent::MEASURES, true)) {
            throw ValidationException::withMessages(['reading_measure' => 'Choose odometer or hour meter.']);
        }
        $value = $data[$field] ?? null;
        if (! is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([$field => 'Give the '.self::unit($measure).' reading.']);
        }

        return [$measure, round((float) $value, 2)];
    }

    private static function condition(mixed $value): string
    {
        if (! is_string($value) || ! array_key_exists($value, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['condition' => 'Say what condition it is in.']);
        }

        return $value;
    }

    private static function entry(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (! Access::entries()->where('status', '!=', 'draft')->whereKey($value)->exists()) {
            throw ValidationException::withMessages(['entry_id' => 'Choose a submitted inspection entry you can read.']);
        }

        return $value;
    }

    private static function unit(?string $measure): string
    {
        return $measure === 'hour_meter' ? 'hour meter' : 'odometer';
    }

    private static function key(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 64) : null;
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 2000);
    }
}
