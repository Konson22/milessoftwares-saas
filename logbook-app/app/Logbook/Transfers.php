<?php

namespace App\Logbook;

use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Models\User;
use App\Models\WorkspaceMember;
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
            return $query;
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

    /** The receiving side confirms: custody and location move now. */
    public static function receive(AssetTransfer $transfer, User $by, ?string $condition, ?string $note): AssetTransfer
    {
        if ($condition !== null && $condition !== '' && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['received_condition' => 'Choose one of the conditions offered.']);
        }

        return DB::transaction(function () use ($transfer, $by, $condition, $note) {
            $transfer = AssetTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::receives($transfer), 403, 'Only the receiving side confirms this transfer.');
            if ($transfer->status !== 'approved') {
                throw ValidationException::withMessages(['transfer' => $transfer->status === 'requested' ? 'It is not approved yet.' : 'This transfer is '.mb_strtolower(AssetTransfer::STATUSES[$transfer->status]).'.']);
            }
            $resource = LogResource::query()->whereKey($transfer->resource_id)->lockForUpdate()->firstOrFail();
            $condition = $condition !== null && $condition !== '' ? $condition : null;
            if ($transfer->to_type !== null) {
                // Custody is kept by day: one set today is replaced from tomorrow at the earliest.
                $current = Assignments::custodianRow($resource->id);
                if ($current !== null && $current->starts_on->toDateString() >= Assignments::today()) {
                    throw ValidationException::withMessages(['transfer' => 'Its custodian was set today. Confirm receipt from tomorrow.']);
                }
                Assignments::makeCustodian($resource, [
                    'target_type' => $transfer->to_type, 'target_id' => $transfer->to_id, 'condition' => $condition,
                    'note' => "Transfer {$transfer->reference}",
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
            $transfer->forceFill([
                'status' => 'completed', 'received_by' => $by->id, 'received_at' => now(), 'received_condition' => $condition,
                'received_note' => self::text($note), 'revision' => $transfer->revision + 1,
            ])->save();
            AuditTrail::record('resource.transfer_completed', $resource, $by, ['transfer' => $transfer->reference, 'to' => self::destination($transfer), 'condition' => $condition]);
            Notifications::later(self::class, 'notify', [$transfer->id, $by->id, 'transfer.completed']);

            return $transfer;
        });
    }

    public static function cancel(AssetTransfer $transfer, User $by, ?string $reason): AssetTransfer
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['cancelled_reason' => 'Say why it is cancelled.']);

        return DB::transaction(function () use ($transfer, $by, $reason) {
            $transfer = AssetTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless($transfer->requested_by === $by->id || self::approves(), 403, 'Only the requester or an approver cancels this.');
            if (! $transfer->isOpen()) {
                throw ValidationException::withMessages(['transfer' => 'This transfer is '.mb_strtolower(AssetTransfer::STATUSES[$transfer->status]).'.']);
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
            default => [$transfer->requested_by],
        };
        $title = match ($event) {
            'transfer.requested' => "{$transfer->reference}: transfer of {$label} to approve",
            'transfer.approved' => "{$transfer->reference}: confirm when you receive {$label}",
            'transfer.rejected' => "{$transfer->reference} rejected",
            default => "{$transfer->reference}: {$label} received",
        };
        foreach (array_unique($recipients) as $userId) {
            Notifications::tell((string) $userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title, 'body' => self::destination($transfer),
                'subject_type' => 'transfer', 'subject_id' => $transfer->id, 'link' => 'transfers',
                'dedupe' => "transfer:{$transfer->id}:{$event}", 'email' => $event === 'transfer.approved',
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
            $transfer->forceFill(['status' => $to, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'revision' => $transfer->revision + 1])->save();
            AuditTrail::record("resource.transfer_{$to}", $transfer->resource()->firstOrFail(), $by, ['transfer' => $transfer->reference, 'note' => $note]);
            Notifications::later(self::class, 'notify', [$transfer->id, $by->id, "transfer.{$to}"]);

            return $transfer;
        });
    }

    private static function validTarget(string $type, string $id): bool
    {
        return match ($type) {
            'user' => WorkspaceMember::query()->ofUser($id)->exists(),
            'person' => Person::query()->whereKey($id)->whereNull('user_id')->where('employment_status', '!=', 'left')->exists(),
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
