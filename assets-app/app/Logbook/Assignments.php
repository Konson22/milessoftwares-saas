<?php

namespace App\Logbook;

use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheetVersion;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who an asset is assigned to (ADR-0032 §3): a vehicle's drivers. Only
 * managers assign. A sheet set to "assigned only" lets a person record an
 * asset only on a day it is assigned to them; the server checks it at
 * submission, whatever the form offered.
 */
final class Assignments
{
    /**
     * Assigns the asset to a person from a day, optionally to a day.
     *
     * @param  array{user_id?: mixed, starts_on?: mixed, ends_on?: mixed, note?: mixed}  $data
     */
    public static function assign(LogResource $resource, array $data, User $by): ResourceAssignment
    {
        $userId = is_string($data['user_id'] ?? null) ? $data['user_id'] : '';
        $starts = self::day($data['starts_on'] ?? null) ?? self::today();
        $ends = self::day($data['ends_on'] ?? null);
        $errors = [];
        if ($resource->status === 'retired') {
            $errors['user_id'] = 'A retired asset is not assigned to anyone.';
        } elseif ($userId === '' || ! WorkspaceMember::query()->ofUser($userId)->exists()) {
            $errors['user_id'] = 'Choose a person of this workspace.';
        }
        if (($data['starts_on'] ?? null) !== null && ($data['starts_on'] ?? '') !== '' && self::day($data['starts_on']) === null) {
            $errors['starts_on'] = 'Give the first day as a date.';
        }
        if (($data['ends_on'] ?? '') !== '' && ($data['ends_on'] ?? null) !== null && $ends === null) {
            $errors['ends_on'] = 'Give the last day as a date.';
        } elseif ($ends !== null && $ends < $starts) {
            $errors['ends_on'] = 'The last day is before the first day.';
        }
        if ($errors === [] && self::overlapping($resource->id, $userId, $starts, $ends)) {
            $errors['user_id'] = 'This person is already assigned to this asset on some of those days.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($resource, $userId, $starts, $ends, $data, $by) {
            $assignment = ResourceAssignment::query()->create([
                'log_resource_id' => $resource->id,
                'user_id' => $userId,
                'starts_on' => $starts,
                'ends_on' => $ends,
                'note' => is_string($data['note'] ?? null) && trim($data['note']) !== '' ? mb_substr(trim($data['note']), 0, 500) : null,
                'created_by' => $by->id,
            ]);
            AuditTrail::record('resource.assigned', $resource, $by, [
                'user_id' => $userId, 'user' => Tasks::name($userId), 'from' => $starts, 'to' => $ends,
            ]);

            return $assignment;
        });
    }

    public const CUSTODIAN_TARGETS = ['user', 'person', 'department', 'location'];

    /**
     * Makes someone, a department or a location the asset's custodian from
     * a day (ADR-0034 §9). There is one custodian at a time: the current
     * one's custody ends the day before. Nothing is overwritten; the
     * custody history is the list of these rows.
     *
     * ADR-0040 O3: the assignment type follows the target — staff (a member
     * or a person), office (a place other than a store, shared use, with an
     * accountable staff member who acknowledges it), store (unallocated) or
     * department. Whoever holds it personally returns it before it goes
     * anywhere else; another branch's office, store or staff is reached by a
     * transfer.
     *
     * @param  array{target_type?: mixed, target_id?: mixed, accountable_person_id?: mixed, starts_on?: mixed, condition?: mixed, allocation_type?: mixed, expected_return_on?: mixed, accessories?: mixed, source?: mixed, source_reference?: mixed, skip_movement?: bool, note?: mixed}  $data
     */
    public static function makeCustodian(LogResource $resource, array $data, User $by): ResourceAssignment
    {
        $type = is_string($data['target_type'] ?? null) ? $data['target_type'] : '';
        $id = is_string($data['target_id'] ?? null) ? $data['target_id'] : '';
        $starts = self::day($data['starts_on'] ?? null) ?? self::today();
        $condition = is_string($data['condition'] ?? null) && $data['condition'] !== '' ? $data['condition'] : null;
        // ADR-0039: how it is held. Departments and locations hold for shared use.
        $allocation = is_string($data['allocation_type'] ?? null) && $data['allocation_type'] !== '' ? $data['allocation_type']
            : (in_array($type, ['department', 'location'], true) ? 'shared' : 'individual');
        if ($resource->status === 'retired') {
            throw ValidationException::withMessages(['target_id' => 'A retired asset has no custodian.']);
        }
        if ($condition !== null && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['condition' => 'Choose one of the conditions offered.']);
        }
        if (! array_key_exists($allocation, AllocationPolicy::TYPES)) {
            throw ValidationException::withMessages(['allocation_type' => 'Choose one of the allocation types offered.']);
        }
        // ADR-0039 A2: when it is due back; temporary and replacement custody must say.
        $returnOn = self::day($data['expected_return_on'] ?? null);
        if ($returnOn === null && in_array($allocation, ['temporary', 'replacement'], true)) {
            throw ValidationException::withMessages(['expected_return_on' => 'Give the day it is expected back.']);
        }
        if ($returnOn !== null && $returnOn < $starts) {
            throw ValidationException::withMessages(['expected_return_on' => 'It cannot be due back before it is issued.']);
        }
        $valid = match ($type) {
            'user' => WorkspaceMember::query()->ofUser($id)->exists(),
            'person' => Person::query()->whereKey($id)->whereNull('user_id')->exists(),
            'department' => array_key_exists($id, Departments::names()),
            'location' => Location::query()->whereKey($id)->where('active', true)->exists(),
            default => false,
        };
        if (! $valid) {
            throw ValidationException::withMessages(['target_id' => match ($type) {
                'person' => 'Choose a person without a login (people with an account are chosen as members).',
                'department' => 'Choose one of the workspace departments.',
                'location' => 'Choose an active location.',
                default => 'Choose a member of this workspace.',
            }]);
        }
        // Brief §5: nothing new is allocated to someone who left or is suspended.
        $profile = in_array($type, ['user', 'person'], true) ? AllocationPolicy::profile($type, $id) : null;
        if (in_array($profile?->employment_status, Person::INACTIVE, true)) {
            throw ValidationException::withMessages(['target_id' => 'They are no longer active here: nothing new is allocated to them.']);
        }
        // ADR-0040 O3: the assignment type, and who answers for shared custody.
        $place = $type === 'location' ? Location::query()->find($id) : null;
        $assignmentType = match ($type) {
            'user', 'person' => 'staff',
            'department' => 'department',
            // An office or room is used by an office; a store holds it unallocated; a site or other place
            // is just where it is kept.
            default => match ($place?->kind) {
                'store' => 'store', 'office', 'room' => 'office', default => 'location',
            },
        };
        $accountable = is_string($data['accountable_person_id'] ?? null) && $data['accountable_person_id'] !== ''
            ? $data['accountable_person_id'] : $place?->responsible_person_id;
        if ($accountable !== null && $type === 'location') {
            $person = Person::query()->find($accountable);
            if ($person === null || in_array($person->employment_status, Person::INACTIVE, true)) {
                throw ValidationException::withMessages(['accountable_person_id' => 'Choose an active staff member as the accountable custodian.']);
            }
        } else {
            $accountable = null;
        }
        if ($assignmentType === 'office' && $accountable === null) {
            throw ValidationException::withMessages(['accountable_person_id' => 'Name the staff member accountable for it in this office (brief §12).']);
        }
        // Brief §16: another branch's office, store or staff is reached by a transfer.
        $targetBranch = $place !== null ? $place->branch_id : $profile?->branch_id;
        if (($data['source'] ?? null) !== 'transfer' && $resource->branch_id !== null && $targetBranch !== null && $targetBranch !== $resource->branch_id) {
            throw ValidationException::withMessages(['target_id' => 'That is in another branch: transfer the asset to it.']);
        }

        return DB::transaction(function () use ($resource, $type, $id, $starts, $condition, $allocation, $returnOn, $data, $by, $assignmentType, $accountable) {
            // Two officers issuing the same asset, or the last slot of the same holder, at once: one waits.
            $locked = LogResource::query()->whereKey($resource->id)->lockForUpdate()->firstOrFail();
            if (in_array($type, ['user', 'person'], true)) {
                AllocationPolicy::lockHolder($type, $id);
            }
            // The latest custody (cancelled ones cover nothing): a new one starts after it.
            $current = ResourceAssignment::query()->where('log_resource_id', $resource->id)->where('role', 'custodian')
                ->orderByDesc('starts_on')->get()
                ->first(fn (ResourceAssignment $a) => $a->ends_on === null || $a->ends_on->greaterThanOrEqualTo($a->starts_on));
            // Brief §10/§12: not issued to staff or an office when lost, damaged, under repair, in transit,
            // retired or disposed (a store takes it whatever its state); nor while someone holds it personally
            // (they return it first: brief §13, no conflicting assignments). A transfer receipt is the
            // transfer's own path.
            if (($data['source'] ?? null) !== 'transfer') {
                $status = AssetStatus::of($locked);
                if ($assignmentType !== 'store' && in_array($status, AssetStatus::NOT_ISSUABLE, true)) {
                    throw ValidationException::withMessages(['target_id' => 'It cannot be issued: it is '.mb_strtolower(AssetStatus::STATUSES[$status]).'.']);
                }
                if ($current !== null && ($current->user_id !== null || $current->person_id !== null)
                    && ($current->ends_on === null || $current->ends_on->toDateString() >= $starts) && ! self::sameHolder($current, $type, $id)) {
                    throw ValidationException::withMessages(['target_id' => "It is allocated to {$current->holder()}: record its return first."]);
                }
            }
            if ($current !== null && $current->starts_on->toDateString() >= $starts) {
                throw ValidationException::withMessages(['starts_on' => 'A custodian is already set from that day or later. Choose a later day.']);
            }
            if ($current !== null && ($current->ends_on === null || $current->ends_on->toDateString() >= $starts) && self::sameHolder($current, $type, $id)) {
                throw ValidationException::withMessages(['target_id' => 'This is already the custodian.']);
            }
            if ($current !== null && $current->ends_on !== null && $current->ends_on->toDateString() < $starts) {
                $current = null;
            }
            // Brief §18: an approved or dispatched transfer holds the asset; only its receipt moves custody.
            if (($data['source'] ?? null) !== 'transfer' && AssetTransfer::query()->where('resource_id', $resource->id)
                ->whereIn('status', ['approved', 'in_transit', 'disputed'])->exists()) {
                throw ValidationException::withMessages(['target_id' => 'A transfer of this asset is under way: its custody changes when the transfer is received.']);
            }
            // Allocation limits, checked here at execution whatever screen asked (ADR-0039 D5).
            $exception = AllocationPolicy::assertAllowed($resource, $type, $id, $starts, $allocation);

            $previous = $current?->holder();
            if ($current !== null) {
                $current->forceFill([
                    'ends_on' => CarbonImmutable::parse($starts)->subDay()->toDateString(), 'ended_at' => now(), 'ended_by' => $by->id,
                ])->save();
            }
            $assignment = ResourceAssignment::query()->create([
                'log_resource_id' => $resource->id,
                'role' => 'custodian',
                $type === 'user' ? 'user_id' : "{$type}_id" => $id,
                'starts_on' => $starts,
                'condition' => $condition,
                'allocation_type' => $allocation,
                'assignment_type' => $assignmentType,
                'accountable_person_id' => $accountable,
                'policy_exception_id' => $exception?->id,
                'expected_return_on' => $returnOn,
                'note' => is_string($data['note'] ?? null) && trim($data['note']) !== '' ? mb_substr(trim($data['note']), 0, 500) : null,
                'created_by' => $by->id,
            ]);
            AuditTrail::record('resource.custodian_changed', $resource, $by, [
                'from' => $previous, 'to' => $assignment->holder(), 'type' => $type, 'starts_on' => $starts, 'condition' => $condition,
                'allocation_type' => $allocation, 'policy_exception' => $exception?->reference, 'expected_return_on' => $returnOn,
                'assignment_type' => $assignmentType, 'accountable' => $assignment->accountable?->name,
            ]);
            // Brief §16: every physical issue has a handover record.
            $handover = Handovers::issue($assignment, $by, $data);
            // Brief §17: and a movement, unless the caller records a fuller one (a transfer receipt).
            if (($data['skip_movement'] ?? false) !== true) {
                Movements::record($resource, $current !== null ? 'reassignment' : 'issue', [
                    'from' => $current, 'to' => $assignment, 'reason' => $assignment->note, 'executed_by' => $by->id,
                    'source_type' => is_string($data['source'] ?? null) ? $data['source'] : 'handover',
                    'source_id' => $handover->id, 'source_reference' => is_string($data['source_reference'] ?? null) ? $data['source_reference'] : $handover->reference,
                ]);
            }

            return $assignment;
        });
    }

    /** The custodian on a day (today by default), if any. */
    public static function custodianRow(string $resourceId, ?string $day = null): ?ResourceAssignment
    {
        $day ??= self::today();

        return ResourceAssignment::query()->where('log_resource_id', $resourceId)->where('role', 'custodian')
            ->whereDate('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            ->latest('starts_on')->first()
            // One starting later is the custodian too once its day comes; for checks, the open one counts.
            ?? ResourceAssignment::query()->where('log_resource_id', $resourceId)->where('role', 'custodian')
                ->whereNull('ends_on')->whereDate('starts_on', '>', $day)->latest('starts_on')->first();
    }

    private static function sameHolder(ResourceAssignment $a, string $type, string $id): bool
    {
        return match ($type) {
            'user' => $a->user_id === $id,
            'person' => $a->person_id === $id,
            'department' => $a->department_id === $id,
            default => $a->location_id === $id,
        };
    }

    /**
     * Ends an assignment: its last day becomes today (the person may still
     * record today's trips). One that has not started yet is cancelled.
     */
    public static function end(ResourceAssignment $assignment, User $by): ResourceAssignment
    {
        if ($assignment->ended_at !== null) {
            throw ValidationException::withMessages(['assignment' => 'This assignment has already ended.']);
        }
        $today = self::today();
        $starts = $assignment->starts_on->toDateString();
        if ($assignment->ends_on !== null && $assignment->ends_on->toDateString() < $today) {
            throw ValidationException::withMessages(['assignment' => 'This assignment is already over.']);
        }
        // ADR-0039 A2 (brief §16): a person's custody ends only when a return is received.
        if ($assignment->role === 'custodian' && ($assignment->user_id !== null || $assignment->person_id !== null) && $starts <= $today) {
            throw ValidationException::withMessages(['assignment' => 'Record a return instead: custody ends when an officer confirms the asset is back.']);
        }

        return self::close($assignment, $by);
    }

    /**
     * Ends an assignment today (one not started yet is cancelled). For a
     * person's custody, only Handovers::receive calls this.
     */
    public static function close(ResourceAssignment $assignment, User $by): ResourceAssignment
    {
        $today = self::today();
        $starts = $assignment->starts_on->toDateString();

        return DB::transaction(function () use ($assignment, $by, $today, $starts) {
            // Not started yet: it never covers a day (the day before its first).
            $last = $starts > $today ? CarbonImmutable::parse($starts)->subDay()->toDateString() : $today;
            $assignment->forceFill(['ends_on' => $last, 'ended_at' => now(), 'ended_by' => $by->id])->save();
            AuditTrail::record($starts > $today ? 'resource.assignment_cancelled' : 'resource.assignment_ended', $assignment->resource, $by, [
                'user_id' => $assignment->user_id, 'user' => $assignment->holder(), 'role' => $assignment->role, 'to' => $last,
            ]);

            return $assignment;
        });
    }

    /**
     * Ids of the assets assigned to a person on a day.
     *
     * @return list<string>
     */
    public static function assetIdsFor(string $userId, string $day): array
    {
        $standing = array_map('strval', ResourceAssignment::query()->where('user_id', $userId)
            ->whereDate('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            ->pluck('log_resource_id')->all());

        // ADR-0032 §4: a planned trip assigns its vehicle to its driver for its day.
        return array_values(array_unique([...$standing, ...Dispatches::assetIdsFor($userId, $day)]));
    }

    public static function allows(string $resourceId, string $userId, string $day): bool
    {
        return in_array($resourceId, self::assetIdsFor($userId, $day), true);
    }

    /**
     * A person's assignments that are not over, for their phone: it checks
     * the day offline the way the server does.
     *
     * @return list<array{resourceId: string, from: string, to: string|null}>
     */
    public static function currentFor(string $userId): array
    {
        $today = self::today();

        return array_values(ResourceAssignment::query()->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->orderBy('starts_on')->get()
            ->filter(fn (ResourceAssignment $a) => $a->ends_on === null || $a->ends_on->greaterThanOrEqualTo($a->starts_on))
            ->map(fn (ResourceAssignment $a) => ['resourceId' => $a->log_resource_id, 'from' => $a->starts_on->toDateString(), 'to' => $a->ends_on?->toDateString()])
            ->all());
    }

    /** The sheet lets only the people an asset is assigned to record it. */
    public static function required(?LogSheetVersion $version): bool
    {
        return ($version?->recording['assigned_only'] ?? false) === true;
    }

    /**
     * Refuses an entry whose asset is not assigned to its author on the
     * day the activity started (ADR-0032 §3.3).
     *
     * @param  array<string, mixed>  $values
     */
    public static function check(LogSheetVersion $version, array $values, string $authorId, CarbonInterface $at): void
    {
        if (! self::required($version)) {
            return;
        }
        $field = Recording::subjectField($version);
        $resourceId = $field === null ? null : ($values[$field] ?? null);
        if (! is_string($resourceId) || $resourceId === '') {
            return;
        }
        $day = self::localDay($at);
        if (! self::allows($resourceId, $authorId, $day)) {
            $code = LogResource::query()->whereKey($resourceId)->value('code') ?? 'This asset';
            throw ValidationException::withMessages([
                "values.{$field}" => "{$code} is not assigned to you on ".CarbonImmutable::parse($day)->format('j M Y').'. A manager assigns vehicles and other assets.',
            ]);
        }
    }

    public static function localDay(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::tz())->toDateString();
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::tz())->toDateString();
    }

    public static function timezone(): string
    {
        return self::tz();
    }

    private static function tz(): string
    {
        return Workspace::current()->timezone ?? 'UTC';
    }

    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }

    private static function overlapping(string $resourceId, string $userId, string $starts, ?string $ends): bool
    {
        return ResourceAssignment::query()->where('log_resource_id', $resourceId)->where('user_id', $userId)->where('role', 'operator')
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $starts))
            ->when($ends !== null, fn ($q) => $q->whereDate('starts_on', '<=', $ends))
            // A cancelled one (last day before its first) covers nothing.
            ->get()->contains(fn (ResourceAssignment $a) => $a->ends_on === null || $a->ends_on->greaterThanOrEqualTo($a->starts_on));
    }
}
