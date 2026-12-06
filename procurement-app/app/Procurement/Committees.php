<?php

namespace App\Procurement;

use App\Models\User;
use App\Models\WorkspaceMember;
use App\Procurement\Models\Committee;
use App\Procurement\Models\CommitteeMember;
use App\Procurement\Models\ConflictDeclaration;
use App\Procurement\Models\SourcingEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Evaluation committees and conflict-of-interest declarations (ADR-0041 D6).
 *
 * - An event may use a committee; the policy may require one for some
 *   methods. Its members are copied when the event is issued.
 * - With a committee, only its scoring members (chair, member, technical,
 *   financial) evaluate; secretaries and observers do not.
 * - With declarations required, nobody scores before declaring "no
 *   conflict". Whoever declares a conflict never scores the event, and any
 *   score they gave before stops counting.
 */
final class Committees
{
    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }

    /** @return Collection<int, Committee> */
    public static function all(bool $activeOnly = false): Collection
    {
        return Committee::query()->with('members')->when($activeOnly, fn ($q) => $q->where('active', true))->orderBy('name')->get();
    }

    /** @param  array<string, mixed>  $data  name, description, active */
    public static function save(?Committee $committee, array $data, User $by): Committee
    {
        $name = trim((string) preg_replace('/\s+/', ' ', (string) ($data['name'] ?? '')));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the committee.']);
        }
        $taken = Committee::query()->where('name_key', self::key($name))->when($committee, fn ($q) => $q->whereKeyNot($committee->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'A committee already has this name.']);
        }

        return DB::transaction(function () use ($committee, $data, $name, $by) {
            $model = $committee ?? new Committee;
            $model->fill([
                'name' => $name, 'name_key' => self::key($name),
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'active' => (bool) ($data['active'] ?? true),
            ]);
            $changed = array_keys($model->getDirty());
            $model->save();
            AuditTrail::record($committee === null ? 'committee.created' : 'committee.updated', $model, $by, ['changed' => $changed]);

            return $model;
        });
    }

    /** Adds a member of the organization, or changes the role of one already in. */
    public static function setMember(Committee $committee, string $userId, string $role, User $by): CommitteeMember
    {
        if (! array_key_exists($role, Committee::ROLES)) {
            throw ValidationException::withMessages(['role' => 'Choose a role.']);
        }
        if (! WorkspaceMember::query()->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Choose a member of this organization.']);
        }
        $user = User::query()->findOrFail($userId);

        return DB::transaction(function () use ($committee, $user, $role, $by) {
            if ($role === 'chair') {
                $chair = CommitteeMember::query()->where('committee_id', $committee->id)->where('role', 'chair')->where('user_id', '!=', $user->id)->first();
                if ($chair !== null) {
                    throw ValidationException::withMessages(['role' => "{$chair->user_name} already chairs this committee. Change their role first."]);
                }
            }
            $member = CommitteeMember::query()->firstOrNew(['committee_id' => $committee->id, 'user_id' => $user->id]);
            $before = $member->exists ? $member->role : null;
            $member->fill(['user_name' => $user->name, 'role' => $role])->save();
            AuditTrail::record($before === null ? 'committee.member_added' : 'committee.member_changed', $committee, $by, [
                'member' => $user->name, 'role' => $role, 'previous_role' => $before,
            ]);

            return $member;
        });
    }

    public static function removeMember(Committee $committee, CommitteeMember $member, User $by): void
    {
        if ($member->committee_id !== $committee->id) {
            abort(404);
        }
        DB::transaction(function () use ($committee, $member, $by) {
            $member->delete();
            // Events already issued keep the members copied then.
            AuditTrail::record('committee.member_removed', $committee, $by, ['member' => $member->user_name, 'role' => $member->role]);
        });
    }

    /** Chooses (or clears) the committee of a draft event. */
    public static function assign(SourcingEvent $event, ?string $committeeId, User $by): void
    {
        DB::transaction(function () use ($event, $committeeId, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->status !== 'draft') {
                throw ValidationException::withMessages(['committee_id' => 'The committee is chosen while the event is a draft; it is fixed once issued.']);
            }
            $committee = null;
            if ($committeeId !== null && $committeeId !== '') {
                $committee = Committee::query()->whereKey($committeeId)->where('active', true)->first();
                if ($committee === null) {
                    throw ValidationException::withMessages(['committee_id' => 'Choose one of your active committees.']);
                }
            }
            $event->forceFill(['committee_id' => $committee?->id])->save();
            AuditTrail::record('sourcing.committee_set', $event, $by, ['committee' => $committee?->name]);
        });
    }

    /**
     * At issue: checks the committee the policy asks for and copies its
     * members into the event. Called inside Sourcing::issue's lock.
     *
     * @param  array{committee_required: bool}  $policy
     */
    public static function fixAtIssue(SourcingEvent $event, array $policy): void
    {
        if ($event->committee_id === null) {
            if ($policy['committee_required']) {
                throw ValidationException::withMessages(['committee_id' => 'Your policy needs an evaluation committee for this method. Choose one before issuing.']);
            }

            return;
        }
        $committee = Committee::query()->whereKey($event->committee_id)->first();
        if ($committee === null || ! $committee->active) {
            throw ValidationException::withMessages(['committee_id' => 'The chosen committee is no longer in use. Choose another.']);
        }
        $members = $event->committeeMembers();
        if (collect($members)->whereIn('role', Committee::SCORING)->isEmpty()) {
            throw ValidationException::withMessages(['committee_id' => "{$committee->name} has nobody who scores offers. Add a chair, member or evaluator."]);
        }
        $event->forceFill(['committee_snapshot' => $members]);
    }

    /** The committee role of this person in the event, or null. */
    public static function roleOf(SourcingEvent $event, string $userId): ?string
    {
        foreach ($event->committeeMembers() as $member) {
            if ($member['user_id'] === $userId) {
                return $member['role'];
            }
        }

        return null;
    }

    /** May this person declare for this event? Committee members do; without a committee, evaluators. */
    public static function mayDeclare(SourcingEvent $event, User $user): bool
    {
        if (! in_array($event->status, ['issued', 'closed', 'evaluation'], true)) {
            return false;
        }

        return $event->committee_id !== null
            ? self::roleOf($event, $user->id) !== null
            : Gate::forUser($user)->allows('procurement.evaluate');
    }

    public static function declare(SourcingEvent $event, bool $hasConflict, ?string $details, User $by): ConflictDeclaration
    {
        return DB::transaction(function () use ($event, $hasConflict, $details, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (! self::mayDeclare($event, $by)) {
                throw ValidationException::withMessages(['has_conflict' => in_array($event->status, ['issued', 'closed', 'evaluation'], true)
                    ? 'Only the evaluators of this event declare conflicts of interest for it.'
                    : 'Declarations are made while the event is open, closed or in evaluation.']);
            }
            $details = trim((string) $details) ?: null;
            if ($hasConflict && $details === null) {
                throw ValidationException::withMessages(['details' => 'Describe the conflict: which supplier, and how you are connected.']);
            }
            $existing = ConflictDeclaration::query()->where('sourcing_event_id', $event->id)->where('user_id', $by->id)->first();
            if ($existing !== null && $existing->has_conflict) {
                throw ValidationException::withMessages(['has_conflict' => 'You declared a conflict for this event. It stays on record and cannot be withdrawn.']);
            }
            if ($existing !== null && ! $hasConflict) {
                throw ValidationException::withMessages(['has_conflict' => 'You already declared no conflict. If that has changed, declare the conflict.']);
            }
            $declaration = $existing ?? new ConflictDeclaration(['sourcing_event_id' => $event->id, 'user_id' => $by->id]);
            $declaration->fill(['user_name' => $by->name, 'has_conflict' => $hasConflict, 'details' => $details, 'declared_at' => now()])->save();
            AuditTrail::record($hasConflict ? 'sourcing.conflict_declared' : 'sourcing.no_conflict_declared', $event, $by, [
                'changed_from_no_conflict' => $existing !== null,
            ]);

            return $declaration;
        });
    }

    /**
     * Why this person may not score this event, or null when they may.
     */
    public static function scoringRefusal(SourcingEvent $event, User $user): ?string
    {
        if ($event->committee_id !== null) {
            $role = self::roleOf($event, $user->id);
            if ($role === null) {
                return 'Only members of the evaluation committee score this event.';
            }
            if (! in_array($role, Committee::SCORING, true)) {
                return 'As '.mb_strtolower(explode(' (', Committee::ROLES[$role])[0]).' of the committee you do not score offers.';
            }
        }
        $declaration = ConflictDeclaration::query()->where('sourcing_event_id', $event->id)->where('user_id', $user->id)->first();
        if ($declaration?->has_conflict) {
            return 'You declared a conflict of interest for this event, so you do not evaluate it.';
        }
        if ($declaration === null && $event->policy()['conflict_declaration']) {
            return 'Declare whether you have a conflict of interest before scoring.';
        }

        return null;
    }

    /** @return list<string> users whose scores do not count for this event */
    public static function conflicted(SourcingEvent $event): array
    {
        return array_values(ConflictDeclaration::query()->where('sourcing_event_id', $event->id)->where('has_conflict', true)->pluck('user_id')->all());
    }
}
