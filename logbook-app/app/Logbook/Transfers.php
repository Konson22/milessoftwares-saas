<?php

namespace App\Logbook;

use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\TransferConsignment;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asset transfers (ADR-0034 decision 4, §10).
 *
 * - Requested by holders of assets.transfer (or asset managers), to a new
 *   custodian (member, person without a login, department, location)
 *   and/or a new location, with a reason.
 * - Approved or rejected by holders of assets.transfer.approve, never by
 *   whoever asked.
 * - Received: the receiving member confirms it (or, for a person,
 *   department or location, an approver or asset manager on their behalf),
 *   saying the condition it arrived in. Only then does anything move:
 *   custody and location change in the same transaction.
 */
final class Transfers
{
    public const REQUEST = 'logbook.assets.transfer';

    public const APPROVE = 'logbook.assets.transfer.approve';

    public static function requests(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::REQUEST) || $member->can('logbook.assets.manage') || $member->can('logbook.manage');
    }

    public static function approves(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::APPROVE) || $member->can('logbook.manage');
    }

    /** @return Builder<AssetTransfer> */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        $query = AssetTransfer::query();
        if (self::requests($member) || self::approves($member) || $member->can('logbook.reports.view') || $member->can('logbook.audit.view')) {
            // ADR-0039 B3/D4: within the member's branch reach; what they asked for or receive, wherever it comes from.
            return $query->where(fn (Builder $q) => $q->whereIn('resource_id', Assets::visible($member)->select('id'))
                ->orWhere('requested_by', $member->id)->orWhere(fn (Builder $t) => $t->where('to_type', 'user')->where('to_id', $member->id))
                ->orWhere(fn (Builder $t) => $t->where('to_type', 'department')->whereIn('to_id', Assets::departments($member) ?? [])));
        }

        // Others: the ones they asked for or are to receive.
        return $query->where(fn (Builder $q) => $q->where('requested_by', $member->id)
            ->orWhere(fn (Builder $t) => $t->where('to_type', 'user')->where('to_id', $member->id)));
    }

    public static function find(string $id): AssetTransfer
    {
        return self::visible()->findOrFail($id);
    }

    /** Who confirms receipt: the receiving member, or an approver or asset manager for anyone else. */
    public static function receives(AssetTransfer $transfer, ?Member $member = null): bool
    {
        $member ??= Member::current();
        if ($transfer->to_type === 'user') {
            return $transfer->to_id === $member->id;
        }

        return self::approves($member) || $member->can('logbook.assets.manage');
    }

    /**
     * @param  array<string, mixed>  $data  to_type, to_id, to_location_id, reason, planned_on
     */
    public static function request(LogResource $resource, array $data, User $by): AssetTransfer
    {
        abort_unless(self::requests(), 403, 'You do not request asset transfers here.');
        $errors = [];
        if (in_array($resource->lifecycle_stage, ['disposed', 'retired'], true)) {
            $errors['resource'] = 'A '.$resource->lifecycle_stage.' asset is not transferred.';
        }
        $type = is_string($data['to_type'] ?? null) && $data['to_type'] !== '' ? $data['to_type'] : null;
        $toId = is_string($data['to_id'] ?? null) && $data['to_id'] !== '' ? $data['to_id'] : null;
        $location = is_string($data['to_location_id'] ?? null) && $data['to_location_id'] !== '' ? $data['to_location_id'] : null;
        if ($type === null && $location === null) {
            $errors['to_id'] = 'Choose who receives it, where it goes, or both.';
        }
        if ($type !== null && ! self::validTarget($type, (string) $toId)) {
            $errors['to_id'] = 'Choose a member, a person without a login, a department or a location of this workspace.';
        }
        if ($location !== null && ! Location::query()->whereKey($location)->where('active', true)->exists()) {
            $errors['to_location_id'] = 'Choose an active location.';
        }
        // ADR-0040 O3: an office takes custody through its accountable custodian.
        if ($type === 'location' && ($place = Location::query()->find($toId)) !== null && in_array($place->kind, ['office', 'room'], true) && $place->responsible_person_id === null) {
            $errors['to_id'] = "{$place->name} has no responsible person: name one on the office first.";
        }
        $reason = self::text($data['reason'] ?? null) ?? ($errors['reason'] = 'Say why it moves.');
        if (AssetTransfer::query()->where('resource_id', $resource->id)->whereIn('status', AssetTransfer::OPEN)->exists()) {
            $errors['resource'] = 'This asset already has a transfer in progress.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($resource, $data, $by, $type, $toId, $location, $reason) {
            $transfer = AssetTransfer::query()->create([
                'reference' => References::next(References::TRANSFERS['sequence'], References::TRANSFERS['prefix']),
                'resource_id' => $resource->id,
                'from_holder' => Assignments::custodianRow($resource->id)?->holder(),
                'from_location_id' => $resource->location_id,
                'to_type' => $type, 'to_id' => $type !== null ? $toId : null, 'to_location_id' => $location,
                'reason' => $reason,
                'planned_on' => is_string($data['planned_on'] ?? null) && $data['planned_on'] !== '' ? $data['planned_on'] : null,
                'requested_by' => $by->id,
            ]);
            AuditTrail::record('resource.transfer_requested', $resource, $by, ['transfer' => $transfer->reference, 'to' => self::destination($transfer)]);
            Notifications::later(self::class, 'notify', [$transfer->id, $by->id, 'transfer.requested']);

            return $transfer;
        });
    }

    public static function approve(AssetTransfer $transfer, User $by, ?string $note): AssetTransfer
    {
        return self::decide($transfer, $by, 'approved', self::text($note));
    }

    public static function reject(AssetTransfer $transfer, User $by, ?string $note): AssetTransfer
    {
        return self::decide($transfer, $by, 'rejected', self::text($note) ?? throw ValidationException::withMessages(['decision_note' => 'Say why it is rejected.']));
    }

    /** Whether the transfer moves the asset somewhere else, so it is dispatched first (brief §18). */
    public static function needsDispatch(AssetTransfer $transfer, ?LogResource $resource = null): bool
    {
        $resource ??= $transfer->resource;

        return $transfer->to_location_id !== null && $transfer->to_location_id !== $resource->location_id;
    }

    /** Whether the receiving side can confirm it now. */
    public static function receivable(AssetTransfer $transfer): bool
    {
        return $transfer->status === 'in_transit' || ($transfer->status === 'approved' && ! self::needsDispatch($transfer));
    }

    /**
     * The source side sends approved transfers off together: they are in
     * transit, in the carrier's charge, until each is received.
     *
     * @param  list<string>  $transferIds
     * @param  array<string, mixed>  $data  carrier, expected_arrival_on, dispatch_condition, notes
     */
    public static function dispatch(array $transferIds, array $data, User $by): TransferConsignment
    {
        abort_unless(self::requests(), 403, 'Only transfer staff dispatch transfers.');
        $carrier = self::text($data['carrier'] ?? null) ?? throw ValidationException::withMessages(['carrier' => 'Say who carries it (a person, a driver or a courier): they answer for it in transit.']);
        $condition = is_string($data['dispatch_condition'] ?? null) && $data['dispatch_condition'] !== '' ? $data['dispatch_condition'] : null;
        if ($condition !== null && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['dispatch_condition' => 'Choose one of the conditions offered.']);
        }
        $arrival = is_string($data['expected_arrival_on'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['expected_arrival_on']) ? $data['expected_arrival_on'] : null;
        if ($arrival !== null && $arrival < Assignments::today()) {
            throw ValidationException::withMessages(['expected_arrival_on' => 'The expected arrival cannot be in the past.']);
        }
        $transferIds = array_values(array_unique(array_filter($transferIds, 'is_string')));
        if ($transferIds === []) {
            throw ValidationException::withMessages(['transfer_ids' => 'Choose the transfers to dispatch.']);
        }

        return DB::transaction(function () use ($transferIds, $carrier, $condition, $arrival, $data, $by) {
            $transfers = self::visible()->whereIn('id', $transferIds)->lockForUpdate()->get();
            if ($transfers->count() !== count($transferIds)) {
                throw ValidationException::withMessages(['transfer_ids' => 'Some of these transfers cannot be found.']);
            }
            foreach ($transfers as $transfer) {
                if ($transfer->status !== 'approved') {
                    throw ValidationException::withMessages(['transfer_ids' => "{$transfer->reference} is ".mb_strtolower(AssetTransfer::STATUSES[$transfer->status]).': only approved transfers are dispatched.']);
                }
            }
            $consignment = TransferConsignment::query()->create([
                'reference' => References::next('consignment', 'CON'), 'dispatched_by' => $by->id, 'dispatched_at' => now(),
                'expected_arrival_on' => $arrival, 'carrier' => mb_substr($carrier, 0, 200), 'notes' => self::text($data['notes'] ?? null),
                'status' => 'in_transit',
            ]);
            foreach ($transfers as $transfer) {
                $resource = LogResource::query()->whereKey($transfer->resource_id)->lockForUpdate()->firstOrFail();
                $transfer->forceFill([
                    'status' => 'in_transit', 'consignment_id' => $consignment->id, 'dispatched_by' => $by->id, 'dispatched_at' => now(),
                    'dispatch_condition' => $condition, 'revision' => $transfer->revision + 1,
                ])->save();
                Movements::record($resource, 'transfer_dispatch', [
                    'from' => Assignments::custodianRow($resource->id), 'to' => ['carrier', null, $carrier],
                    'to_location_id' => null, 'reason' => $transfer->reason, 'initiated_by' => $transfer->requested_by,
                    'approved_by' => $transfer->decided_by, 'executed_by' => $by->id,
                    'source_type' => 'transfer', 'source_id' => $transfer->id, 'source_reference' => $transfer->reference,
                ]);
                AuditTrail::record('resource.transfer_dispatched', $resource, $by, [
                    'transfer' => $transfer->reference, 'consignment' => $consignment->reference, 'carrier' => $carrier, 'condition' => $condition,
                ]);
                Notifications::later(self::class, 'notify', [$transfer->id, $by->id, 'transfer.dispatched']);
            }

            return $consignment;
        });
    }

    /**
     * The receiving side confirms what arrived, asset by asset. Received (or
     * received damaged): custody and location move now. Missing or refused:
     * nothing moves. Damaged, missing and refused stay disputed until resolved.
     */
    public static function receive(AssetTransfer $transfer, User $by, ?string $condition, ?string $note, string $outcome = 'received'): AssetTransfer
    {
        if ($condition !== null && $condition !== '' && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['received_condition' => 'Choose one of the conditions offered.']);
        }
        if (! array_key_exists($outcome, AssetTransfer::OUTCOMES)) {
            throw ValidationException::withMessages(['outcome' => 'Choose what arrived.']);
        }
        if ($outcome !== 'received' && self::text($note) === null) {
            throw ValidationException::withMessages(['received_note' => 'Say what is wrong with the delivery.']);
        }

        return DB::transaction(function () use ($transfer, $by, $condition, $note, $outcome) {
            $transfer = AssetTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::receives($transfer), 403, 'Only the receiving side confirms this transfer.');
            if ($transfer->dispatched_by !== null && $transfer->dispatched_by === $by->id) {
                abort(403, 'Whoever dispatched it does not confirm its receipt.');
            }
            $resource = LogResource::query()->whereKey($transfer->resource_id)->lockForUpdate()->firstOrFail();
            if (! self::receivable($transfer)) {
                throw ValidationException::withMessages(['transfer' => match ($transfer->status) {
                    'requested' => 'It is not approved yet.',
                    'approved' => 'It has not been dispatched yet.',
                    default => 'This transfer is '.mb_strtolower(AssetTransfer::STATUSES[$transfer->status]).'.',
                }]);
            }
            $condition = $condition !== null && $condition !== '' ? $condition : null;
            if (in_array($outcome, ['received', 'damaged'], true)) {
                self::arrive($transfer, $resource, $by, $condition);
            }
            $transfer->forceFill([
                'status' => $outcome === 'received' ? 'completed' : 'disputed', 'receipt_outcome' => $outcome,
                'received_by' => $by->id, 'received_at' => now(), 'received_condition' => $condition,
                'received_note' => self::text($note), 'revision' => $transfer->revision + 1,
            ])->save();
            AuditTrail::record($outcome === 'received' ? 'resource.transfer_completed' : 'resource.transfer_disputed', $resource, $by, [
                'transfer' => $transfer->reference, 'to' => self::destination($transfer), 'condition' => $condition, 'outcome' => $outcome, 'note' => self::text($note),
            ]);
            self::settleConsignment($transfer->consignment_id);
            Notifications::later(self::class, 'notify', [$transfer->id, $by->id, $outcome === 'received' ? 'transfer.completed' : 'transfer.disputed']);

            return $transfer;
        });
    }

    /**
     * An approver or asset officer (not the receiver) settles a disputed
     * delivery: accept it damaged, receive it after all, record it returned
     * to the source, or lost in transit.
     */
    public static function resolve(AssetTransfer $transfer, User $by, string $resolution, ?string $note): AssetTransfer
    {
        abort_unless(self::approves() || Member::current()->can('logbook.assets.manage'), 403, 'Only transfer approvers or asset officers resolve disputes.');
        $note = self::text($note) ?? throw ValidationException::withMessages(['resolution_note' => 'Say how it was resolved.']);

        return DB::transaction(function () use ($transfer, $by, $resolution, $note) {
            $transfer = AssetTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($transfer->status !== 'disputed') {
                throw ValidationException::withMessages(['transfer' => 'Only a disputed transfer is resolved.']);
            }
            $allowed = match ($transfer->receipt_outcome) {
                'damaged' => ['accepted_damaged', 'returned_to_source'],
                'missing' => ['received_late', 'lost'],
                default => ['received_late', 'returned_to_source'],
            };
            if (! in_array($resolution, $allowed, true)) {
                throw ValidationException::withMessages(['resolution' => 'Choose one of the resolutions offered for this delivery.']);
            }
            if ($transfer->received_by === $by->id && $resolution !== 'received_late') {
                abort(403, 'Someone other than the receiver resolves the dispute.');
            }
            $resource = LogResource::query()->whereKey($transfer->resource_id)->lockForUpdate()->firstOrFail();
            if ($resolution === 'received_late') {
                abort_unless(self::receives($transfer) && $transfer->dispatched_by !== $by->id, 403, 'Only the receiving side confirms a late receipt.');
                self::arrive($transfer, $resource, $by, $transfer->received_condition);
            }
            if ($resolution === 'returned_to_source' && $transfer->receipt_outcome === 'damaged') {
                // It had moved: back it goes, as a movement of its own.
                Movements::record($resource, 'correction', [
                    'from' => Assignments::custodianRow($resource->id), 'to' => ['location', $transfer->from_location_id, $transfer->from_holder],
                    'to_location_id' => $transfer->from_location_id, 'reason' => "Returned to source: {$note}", 'executed_by' => $by->id,
                    'source_type' => 'transfer', 'source_id' => $transfer->id, 'source_reference' => $transfer->reference,
                ]);
                if ($transfer->from_location_id !== null) {
                    $resource->forceFill(['location_id' => $transfer->from_location_id])->save();
                }
            }
            $transfer->forceFill([
                'status' => match ($resolution) {
                    'accepted_damaged', 'received_late' => 'completed',
                    'returned_to_source' => 'returned',
                    default => 'lost',
                },
                'resolution' => $resolution, 'resolution_note' => $note, 'resolved_by' => $by->id, 'resolved_at' => now(),
                'revision' => $transfer->revision + 1,
            ])->save();
            AuditTrail::record('resource.transfer_resolved', $resource, $by, ['transfer' => $transfer->reference, 'resolution' => $resolution, 'note' => $note]);
            self::settleConsignment($transfer->consignment_id);

            return $transfer;
        });
    }

    /** Daily: dispatched transfers past their expected arrival, once each. */
    public static function remindUnconfirmed(CarbonInterface $now): int
    {
        $today = CarbonImmutable::parse($now)->setTimezone(Assignments::timezone())->toDateString();
        $sent = 0;
        $late = AssetTransfer::query()->where('status', 'in_transit')
            ->whereHas('consignment', fn ($q) => $q->whereNotNull('expected_arrival_on')->whereDate('expected_arrival_on', '<', $today))->pluck('id');
        foreach ($late as $id) {
            self::notify((string) $id, null, 'transfer.overdue');
            $sent++;
        }

        return $sent;
    }

    /** Custody and location move to the destination, with one movement. */
    private static function arrive(AssetTransfer $transfer, LogResource $resource, User $by, ?string $condition): void
    {
        $before = Assignments::custodianRow($resource->id);
        $fromLocation = $resource->location_id;
        $branchBefore = $resource->branch_id;
        $custody = $before;
        if ($transfer->to_type !== null) {
            // Custody is kept by day: one set today is replaced from tomorrow at the earliest.
            if ($before !== null && $before->starts_on->toDateString() >= Assignments::today()) {
                throw ValidationException::withMessages(['transfer' => 'Its custodian was set today. Confirm receipt from tomorrow.']);
            }
            $custody = Assignments::makeCustodian($resource, [
                'target_type' => $transfer->to_type, 'target_id' => $transfer->to_id, 'condition' => $condition,
                'note' => "Transfer {$transfer->reference}", 'source' => 'transfer', 'source_reference' => $transfer->reference,
                'skip_movement' => true,
            ], $by);
        }
        if ($transfer->to_location_id !== null && $transfer->to_location_id !== $resource->location_id) {
            $from = $resource->location?->path();
            $resource->forceFill(['location_id' => $transfer->to_location_id])->save();
            $resource->unsetRelation('location');
            AuditTrail::record('resource.location_changed', $resource, $by, ['from' => $from, 'to' => $resource->location?->path(), 'transfer' => $transfer->reference]);
        }
        if ($condition !== null && $condition !== $resource->condition) {
            $resource->forceFill(['condition' => $condition])->save();
        }
        // ADR-0040 O3: the receiving branch becomes accountable for it (brief §13, §16).
        $branch = self::destinationBranch($transfer);
        if ($branch !== null && $branch !== $resource->branch_id) {
            $fromBranch = $resource->branch_id;
            $resource->forceFill(['branch_id' => $branch])->save();
            AuditTrail::record('resource.branch_changed', $resource, $by, ['from' => $fromBranch, 'to' => $branch, 'transfer' => $transfer->reference]);
        }
        Movements::record($resource, 'transfer_receipt', [
            'from' => $before, 'to' => $custody, 'from_location_id' => $fromLocation, 'to_location_id' => $resource->location_id,
            'from_branch_id' => $branchBefore, 'condition' => $condition, 'received_by' => $by->id,
            'reason' => $transfer->reason, 'initiated_by' => $transfer->requested_by, 'approved_by' => $transfer->decided_by, 'executed_by' => $by->id,
            'source_type' => 'transfer', 'source_id' => $transfer->id, 'source_reference' => $transfer->reference,
        ]);
    }

    /** The branch of where it goes, or of who receives it. */
    private static function destinationBranch(AssetTransfer $transfer): ?string
    {
        if ($transfer->to_location_id !== null && ($b = Location::query()->whereKey($transfer->to_location_id)->value('branch_id')) !== null) {
            return (string) $b;
        }

        return match ($transfer->to_type) {
            'location' => ($b = Location::query()->whereKey($transfer->to_id)->value('branch_id')) !== null ? (string) $b : null,
            'user', 'person' => AllocationPolicy::profile($transfer->to_type, (string) $transfer->to_id)?->branch_id,
            default => null,
        };
    }

    /** A consignment follows its transfers; it is received only when nothing is left unresolved. */
    private static function settleConsignment(?string $consignmentId): void
    {
        if ($consignmentId === null) {
            return;
        }
        $consignment = TransferConsignment::query()->lockForUpdate()->find($consignmentId);
        if ($consignment === null) {
            return;
        }
        $statuses = AssetTransfer::query()->where('consignment_id', $consignmentId)->pluck('status')->all();
        $inTransit = in_array('in_transit', $statuses, true);
        $status = match (true) {
            $inTransit && count(array_diff($statuses, ['in_transit'])) > 0 => 'partially_received',
            $inTransit => 'in_transit',
            in_array('disputed', $statuses, true) => 'disputed',
            default => 'received',
        };
        $consignment->forceFill(['status' => $status])->save();
    }

    public static function cancel(AssetTransfer $transfer, User $by, ?string $reason): AssetTransfer
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['cancelled_reason' => 'Say why it is cancelled.']);

        return DB::transaction(function () use ($transfer, $by, $reason) {
            $transfer = AssetTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless($transfer->requested_by === $by->id || self::approves(), 403, 'Only the requester or an approver cancels this.');
            if (! in_array($transfer->status, ['requested', 'approved'], true)) {
                throw ValidationException::withMessages(['transfer' => 'This transfer is '.mb_strtolower(AssetTransfer::STATUSES[$transfer->status]).': it can no longer be cancelled.']);
            }
            $transfer->forceFill(['status' => 'cancelled', 'cancelled_reason' => $reason, 'revision' => $transfer->revision + 1])->save();
            AuditTrail::record('resource.transfer_cancelled', $transfer->resource()->firstOrFail(), $by, ['transfer' => $transfer->reference, 'reason' => $reason]);

            return $transfer;
        });
    }

    /** Where it goes, in words. */
    public static function destination(AssetTransfer $transfer): string
    {
        $parts = [];
        if ($transfer->to_type !== null) {
            $parts[] = match ($transfer->to_type) {
                'user' => Tasks::name($transfer->to_id),
                'person' => (string) (Person::query()->whereKey($transfer->to_id)->value('name') ?? 'A removed person'),
                'department' => Departments::names()[(string) $transfer->to_id] ?? 'A removed department',
                default => Location::query()->find($transfer->to_id)?->path() ?? 'A removed location',
            };
        }
        if ($transfer->to_location_id !== null) {
            $parts[] = 'at '.(Location::query()->find($transfer->to_location_id)?->path() ?? 'a removed location');
        }

        return implode(' ', $parts);
    }

    public static function notify(string $transferId, ?string $actorId, string $event): void
    {
        $transfer = AssetTransfer::query()->with('resource:id,code,name')->find($transferId);
        if ($transfer === null) {
            return;
        }
        $label = $transfer->resource->label();
        $recipients = match ($event) {
            'transfer.requested' => Notifications::holders(self::APPROVE),
            'transfer.approved' => $transfer->to_type === 'user' ? [(string) $transfer->to_id] : Notifications::holders('logbook.assets.manage'),
            'transfer.dispatched' => $transfer->to_type === 'user' ? [(string) $transfer->to_id, $transfer->requested_by] : [...Notifications::holders('logbook.assets.manage'), $transfer->requested_by],
            'transfer.disputed' => [...Notifications::holders(self::APPROVE), $transfer->requested_by, (string) $transfer->dispatched_by],
            'transfer.overdue' => array_filter([$transfer->to_type === 'user' ? (string) $transfer->to_id : null, (string) $transfer->dispatched_by, ...Notifications::holders('logbook.assets.manage')]),
            default => [$transfer->requested_by],
        };
        $title = match ($event) {
            'transfer.requested' => "{$transfer->reference}: transfer of {$label} to approve",
            'transfer.approved' => "{$transfer->reference}: confirm when you receive {$label}",
            'transfer.rejected' => "{$transfer->reference} rejected",
            'transfer.dispatched' => "{$transfer->reference}: {$label} is on its way, confirm when it arrives",
            'transfer.disputed' => "{$transfer->reference}: delivery of {$label} disputed (".mb_strtolower(AssetTransfer::OUTCOMES[$transfer->receipt_outcome ?? 'missing']).')',
            'transfer.overdue' => "{$transfer->reference}: {$label} not confirmed received, past its expected arrival",
            default => "{$transfer->reference}: {$label} received",
        };
        foreach (array_unique($recipients) as $userId) {
            Notifications::tell((string) $userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title, 'body' => self::destination($transfer),
                'subject_type' => 'transfer', 'subject_id' => $transfer->id, 'link' => 'transfers',
                'dedupe' => "transfer:{$transfer->id}:{$event}", 'email' => in_array($event, ['transfer.approved', 'transfer.dispatched', 'transfer.disputed', 'transfer.overdue'], true),
            ], null, $actorId);
        }
    }

    private static function decide(AssetTransfer $transfer, User $by, string $to, ?string $note): AssetTransfer
    {
        abort_unless(self::approves(), 403, 'Only transfer approvers decide transfers.');

        return DB::transaction(function () use ($transfer, $by, $to, $note) {
            $transfer = AssetTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($transfer->status !== 'requested') {
                throw ValidationException::withMessages(['transfer' => 'This transfer was already decided.']);
            }
            if ($transfer->requested_by === $by->id) {
                throw ValidationException::withMessages(['decision_note' => 'Someone other than whoever asked for it decides.']);
            }
            // ADR-0039 D5: allocation limits at approval too; receipt checks them again.
            if ($to === 'approved' && in_array($transfer->to_type, ['user', 'person'], true) && $transfer->to_id !== null) {
                AllocationPolicy::assertAllowed($transfer->resource()->firstOrFail(), $transfer->to_type, $transfer->to_id, null, 'individual', 'decision_note');
            }
            // ADR-0039 D1: configured approval steps; only the last approval approves.
            $resource = $transfer->resource()->firstOrFail();
            if (! ApprovalFlow::decide('transfer', $transfer, $by, $to === 'approved', $note, ['category_id' => $resource->category_id, 'department_id' => $resource->department_id], $resource)['final']) {
                return $transfer;
            }
            $transfer->forceFill(['status' => $to, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'revision' => $transfer->revision + 1])->save();
            AuditTrail::record("resource.transfer_{$to}", $resource, $by, ['transfer' => $transfer->reference, 'note' => $note]);
            Notifications::later(self::class, 'notify', [$transfer->id, $by->id, "transfer.{$to}"]);

            return $transfer;
        });
    }

    private static function validTarget(string $type, string $id): bool
    {
        return match ($type) {
            'user' => WorkspaceMember::query()->ofUser($id)->exists(),
            'person' => Person::query()->whereKey($id)->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->exists(),
            'department' => array_key_exists($id, Departments::names()),
            'location' => Location::query()->whereKey($id)->where('active', true)->exists(),
            default => false,
        };
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 2000);
    }
}
