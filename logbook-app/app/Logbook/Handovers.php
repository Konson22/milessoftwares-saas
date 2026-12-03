<?php

namespace App\Logbook;

use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetReplacement;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issue and return handovers (ADR-0039 phase A2, brief §16).
 *
 * - Every custody started by Assignments::makeCustodian writes an issue
 *   handover in the same transaction: issuing officer, holder, accessories,
 *   condition, where it came from (custody, transfer, replacement).
 * - A return is started by the holder (a member) or an asset officer, with
 *   what came back, what is missing, condition, faults and where it goes.
 *   Custody ends only when a receiving officer, never the holder, confirms
 *   receipt (brief §16: not returned until physical receipt is confirmed).
 * - The holder acknowledges each handover: in the app, or an officer
 *   records the signed paper form. This is an acknowledgement, not a
 *   digital signature. Departments and locations need none.
 */
final class Handovers
{
    public static function officer(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can('logbook.assets.manage') || $member->can('logbook.manage');
    }

    /** @return Builder<AssetHandover> */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        $query = AssetHandover::query();
        if (self::officer($member) || $member->can('logbook.reports.view') || $member->can('logbook.audit.view')) {
            // ADR-0039 B3/D4: within the member's branch reach, and always their own.
            return $query->where(fn (Builder $q) => $q->whereIn('log_resource_id', Assets::visible($member)->select('id'))
                ->orWhere(fn (Builder $h) => self::own($h, $member->id)));
        }

        return $query->where(fn (Builder $h) => self::own($h, $member->id));
    }

    /**
     * Handovers the member holds, or answers for as an office's accountable custodian.
     *
     * @param  Builder<AssetHandover>  $q
     * @return Builder<AssetHandover>
     */
    private static function own(Builder $q, string $userId): Builder
    {
        return $q->where(fn (Builder $h) => $h->where('holder_type', 'user')->where('holder_id', $userId))
            ->orWhereIn('accountable_person_id', Person::query()->where('user_id', $userId)->select('id'));
    }

    /**
     * The issue handover of a custody just started. Called inside its transaction.
     *
     * @param  array<string, mixed>  $data  accessories, source, source_reference, remarks
     */
    public static function issue(ResourceAssignment $custody, User $by, array $data): AssetHandover
    {
        [$type, $id] = self::holderOf($custody);
        $self = $type === 'user' && $id === $by->id;
        $handover = AssetHandover::query()->create([
            'reference' => References::next('handover', 'HO'),
            'kind' => 'issue', 'log_resource_id' => $custody->log_resource_id, 'assignment_id' => $custody->id,
            'holder_type' => $type, 'holder_id' => $id, 'status' => 'issued',
            'source' => in_array($data['source'] ?? null, ['transfer', 'replacement'], true) ? $data['source'] : 'custody',
            'source_reference' => is_string($data['source_reference'] ?? null) ? mb_substr($data['source_reference'], 0, 40) : null,
            'accessories' => self::list($data['accessories'] ?? null),
            'condition' => $custody->condition,
            'remarks' => $custody->note,
            'officer_id' => $by->id, 'officer_confirmed_at' => now(),
            // ADR-0040 O3: an office's accountable custodian acknowledges its receipt (brief §15).
            'accountable_person_id' => $custody->assignment_type === 'office' ? $custody->accountable_person_id : null,
            'holder_acknowledged_at' => self::noAckNeeded($custody) || $self ? now() : null,
            'holder_ack_method' => self::noAckNeeded($custody) ? 'not_required' : ($self ? 'in_app' : null),
            'created_by' => $by->id,
        ]);
        if ($handover->awaitsHolder() && ($type === 'user' || $handover->accountable_person_id !== null)) {
            Notifications::later(self::class, 'notify', [$handover->id, $by->id, 'handover.issued']);
        }

        return $handover;
    }

    /**
     * Starts the return of a custody. Nothing ends until receipt is confirmed.
     *
     * @param  array<string, mixed>  $data  accessories, missing_accessories, condition, faults, damaged, return_location_id, remarks
     */
    public static function startReturn(ResourceAssignment $custody, array $data, User $by): AssetHandover
    {
        [$type, $id] = self::holderOf($custody);
        $self = $type === 'user' && $id === $by->id;
        abort_unless($self || self::officer(), 403, 'Only the holder or an asset officer starts a return.');
        if ($custody->role !== 'custodian' || ! self::open($custody)) {
            throw ValidationException::withMessages(['return' => 'This custody is not open.']);
        }
        $condition = is_string($data['condition'] ?? null) && $data['condition'] !== '' ? $data['condition'] : null;
        if ($condition !== null && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['condition' => 'Choose one of the conditions offered.']);
        }
        $location = is_string($data['return_location_id'] ?? null) ? Location::query()->whereKey($data['return_location_id'])->where('active', true)->first() : null;
        if ($location === null) {
            throw ValidationException::withMessages(['return_location_id' => 'Choose where the asset is returned to.']);
        }

        try {
            return DB::transaction(function () use ($custody, $data, $by, $type, $id, $self, $condition, $location) {
                if (AssetHandover::query()->where('assignment_id', $custody->id)->where('status', 'awaiting_receipt')->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['return' => 'A return of this asset is already waiting for receipt.']);
                }
                $handover = AssetHandover::query()->create([
                    'reference' => References::next('handover', 'HO'),
                    'kind' => 'return', 'log_resource_id' => $custody->log_resource_id, 'assignment_id' => $custody->id,
                    'holder_type' => $type, 'holder_id' => $id, 'status' => 'awaiting_receipt',
                    'accessories' => self::list($data['accessories'] ?? null),
                    'missing_accessories' => self::list($data['missing_accessories'] ?? null),
                    'condition' => $condition, 'faults' => self::text($data['faults'] ?? null),
                    'damaged' => filter_var($data['damaged'] ?? false, FILTER_VALIDATE_BOOL),
                    'return_location_id' => $location->id, 'remarks' => self::text($data['remarks'] ?? null),
                    'holder_acknowledged_at' => in_array($type, ['department', 'location'], true) || $self ? now() : null,
                    'holder_ack_method' => in_array($type, ['department', 'location'], true) ? 'not_required' : ($self ? 'in_app' : null),
                    'created_by' => $by->id,
                ]);
                AuditTrail::record('resource.return_started', $custody->resource, $by, [
                    'handover' => $handover->reference, 'holder' => $custody->holder(), 'missing' => $handover->missing_accessories,
                    'condition' => $condition, 'damaged' => $handover->damaged,
                ]);
                Notifications::later(self::class, 'notify', [$handover->id, $by->id, 'handover.return_started']);

                return $handover;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['return' => 'A return of this asset is already waiting for receipt.']);
        }
    }

    /** The receiving officer confirms the asset is back: custody ends, location and condition follow. */
    public static function receive(AssetHandover $handover, User $by, ?string $remarks): AssetHandover
    {
        abort_unless(self::officer(), 403, 'Only asset officers confirm receipt.');

        return DB::transaction(function () use ($handover, $by, $remarks) {
            $handover = AssetHandover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();
            if ($handover->status !== 'awaiting_receipt') {
                throw ValidationException::withMessages(['handover' => 'This return is not waiting for receipt.']);
            }
            if ($handover->holder_type === 'user' && $handover->holder_id === $by->id) {
                abort(403, 'The person returning an asset does not confirm its receipt.');
            }
            $resource = LogResource::query()->whereKey($handover->log_resource_id)->lockForUpdate()->firstOrFail();
            $custody = ResourceAssignment::query()->whereKey($handover->assignment_id)->lockForUpdate()->firstOrFail();
            if (self::open($custody)) {
                Assignments::close($custody, $by);
            }
            $from = $resource->location?->path();
            Movements::record($resource, 'return', [
                'from' => $custody, 'to' => ['location', $handover->return_location_id, $handover->returnLocation?->path()],
                'to_location_id' => $handover->return_location_id, 'reason' => $handover->remarks,
                'condition' => $handover->condition, 'received_by' => $by->id,
                'initiated_by' => $handover->created_by, 'executed_by' => $by->id,
                'source_type' => 'handover', 'source_id' => $handover->id, 'source_reference' => $handover->reference,
            ]);
            $changes = ['location_id' => $handover->return_location_id];
            if ($handover->condition !== null) {
                $changes['condition'] = $handover->condition;
            }
            $resource->forceFill($changes)->save();
            $resource->unsetRelation('location');
            $handover->forceFill([
                'status' => 'received', 'officer_id' => $by->id, 'officer_confirmed_at' => now(),
                'remarks' => trim(($handover->remarks ?? '')."\n".($remarks !== null && trim($remarks) !== '' ? 'Receipt: '.trim($remarks) : '')) ?: null,
            ])->save();
            AuditTrail::record('resource.returned', $resource, $by, [
                'handover' => $handover->reference, 'holder' => $custody->holder(), 'from' => $from, 'to' => $resource->location?->path(),
                'accessories' => $handover->accessories, 'missing' => $handover->missing_accessories,
                'condition' => $handover->condition, 'damaged' => $handover->damaged, 'faults' => $handover->faults,
            ]);
            // A temporary replacement that came back is resolved.
            foreach (AssetReplacement::query()->where('replacement_assignment_id', $custody->id)->where('status', 'open')->get() as $replacement) {
                Replacements::settle($replacement, $by, 'replacement_returned', "Returned with {$handover->reference}.");
            }
            Notifications::later(self::class, 'notify', [$handover->id, $by->id, 'handover.received']);

            return $handover;
        });
    }

    public static function cancelReturn(AssetHandover $handover, User $by): AssetHandover
    {
        abort_unless($handover->created_by === $by->id || self::officer(), 403);
        if ($handover->status !== 'awaiting_receipt') {
            throw ValidationException::withMessages(['handover' => 'Only a return waiting for receipt can be cancelled.']);
        }
        $handover->forceFill(['status' => 'cancelled', 'cancelled_by' => $by->id])->save();
        AuditTrail::record('resource.return_cancelled', $handover->resource, $by, ['handover' => $handover->reference]);

        return $handover;
    }

    /** The holder (a member) acknowledges in the app. */
    public static function acknowledge(AssetHandover $handover, User $by): AssetHandover
    {
        if (! ($handover->holder_type === 'user' && $handover->holder_id === $by->id) && self::accountableUser($handover) !== $by->id) {
            abort(403, 'Only the holder acknowledges their handover.');
        }

        return self::markAcknowledged($handover, $by, 'in_app', null);
    }

    /** An officer records the holder's signed paper form. */
    public static function recordPaper(AssetHandover $handover, User $by, ?string $note): AssetHandover
    {
        abort_unless(self::officer(), 403, 'Only asset officers record signed forms.');
        $note = self::text($note, 500) ?? throw ValidationException::withMessages(['note' => 'Say where the signed form is kept (file reference).']);

        return self::markAcknowledged($handover, $by, 'paper', $note);
    }

    /**
     * Daily: custody due back within two days, and custody overdue, once each.
     */
    public static function remind(CarbonInterface $now): int
    {
        $today = CarbonImmutable::parse($now)->setTimezone(Assignments::timezone())->toDateString();
        $soon = CarbonImmutable::parse($today)->addDays(2)->toDateString();
        $sent = 0;
        $due = ResourceAssignment::query()->where('role', 'custodian')->whereNotNull('expected_return_on')
            ->whereDate('expected_return_on', '<=', $soon)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->with('resource:id,code,name')->get();
        $officers = Notifications::holders('logbook.assets.manage');
        foreach ($due as $custody) {
            $overdue = $custody->expected_return_on->toDateString() < $today;
            $event = $overdue ? 'return.overdue' : 'return.upcoming';
            $recipients = $overdue ? $officers : [];
            if ($custody->user_id !== null) {
                $recipients[] = $custody->user_id;
            }
            foreach (array_unique(array_map('strval', $recipients)) as $userId) {
                $notice = Notifications::notify($userId, [
                    'category' => 'asset', 'event' => $event,
                    'title' => ($overdue ? 'Overdue return: ' : 'Due back soon: ').$custody->resource->label(),
                    'body' => $custody->holder().' · due '.$custody->expected_return_on->toDateString(),
                    'subject_type' => 'resource', 'subject_id' => $custody->log_resource_id, 'link' => 'handovers',
                    'dedupe' => "custody:{$custody->id}:{$event}", 'email' => $overdue,
                ]);
                $sent += $notice !== null ? 1 : 0;
            }
        }

        return $sent;
    }

    public static function notify(string $handoverId, ?string $actorId, string $event): void
    {
        $handover = AssetHandover::query()->with('resource:id,code,name')->find($handoverId);
        if ($handover === null) {
            return;
        }
        $label = $handover->resource->label();
        $recipients = match ($event) {
            'handover.return_started' => Notifications::holders('logbook.assets.manage'),
            default => array_values(array_filter([$handover->holder_type === 'user' ? $handover->holder_id : null, self::accountableUser($handover)])),
        };
        $title = match ($event) {
            'handover.issued' => "{$handover->reference}: please acknowledge receiving {$label}",
            'handover.return_started' => "{$handover->reference}: confirm receipt of returned {$label}",
            default => "{$handover->reference}: return of {$label} received",
        };
        foreach (array_unique($recipients) as $userId) {
            Notifications::tell((string) $userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title,
                'subject_type' => 'handover', 'subject_id' => $handover->id, 'link' => 'handovers',
                'dedupe' => "handover:{$handover->id}:{$event}", 'email' => $event !== 'handover.received',
            ], null, $actorId);
        }
    }

    /** The account of an office handover's accountable custodian, when they sign in. */
    public static function accountableUser(AssetHandover $handover): ?string
    {
        return $handover->accountable_person_id !== null ? Person::query()->whereKey($handover->accountable_person_id)->value('user_id') : null;
    }

    /** A department or store holds it without signing; an office's accountable custodian signs. */
    private static function noAckNeeded(ResourceAssignment $custody): bool
    {
        return $custody->department_id !== null || ($custody->location_id !== null && ! ($custody->assignment_type === 'office' && $custody->accountable_person_id !== null));
    }

    /** @return array{0: string, 1: string} */
    public static function holderOf(ResourceAssignment $custody): array
    {
        return match (true) {
            $custody->user_id !== null => ['user', $custody->user_id],
            $custody->person_id !== null => ['person', $custody->person_id],
            $custody->department_id !== null => ['department', $custody->department_id],
            default => ['location', (string) $custody->location_id],
        };
    }

    public static function open(ResourceAssignment $custody): bool
    {
        return $custody->ended_at === null && ($custody->ends_on === null || $custody->ends_on->toDateString() >= Assignments::today());
    }

    /**
     * @return list<string>|null
     */
    public static function list(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = preg_split('/[,\n]/', $value) ?: [];
        }
        if (! is_array($value)) {
            return null;
        }
        $items = array_values(array_unique(array_filter(array_map(fn ($v) => is_string($v) ? mb_substr(trim($v), 0, 80) : '', $value), fn ($v) => $v !== '')));

        return $items === [] ? null : array_slice($items, 0, 30);
    }

    private static function markAcknowledged(AssetHandover $handover, User $by, string $method, ?string $note): AssetHandover
    {
        return DB::transaction(function () use ($handover, $by, $method, $note) {
            $handover = AssetHandover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();
            if (! $handover->awaitsHolder()) {
                throw ValidationException::withMessages(['handover' => 'Nothing is waiting to be acknowledged on this handover.']);
            }
            $handover->forceFill([
                'holder_acknowledged_at' => now(), 'holder_ack_method' => $method, 'holder_ack_recorded_by' => $by->id, 'holder_ack_note' => $note,
            ])->save();
            AuditTrail::record('resource.handover_acknowledged', $handover->resource, $by, [
                'handover' => $handover->reference, 'method' => $method, 'note' => $note,
            ]);

            return $handover;
        });
    }

    private static function text(mixed $value, int $max = 2000): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? mb_substr($value, 0, $max) : null;
    }
}
