<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Policy exceptions (ADR-0039 D7, brief §14).
 *
 * pending → approved (shown "active" inside its dates) → expired | closed
 * | revoked; pending → rejected | cancelled.
 *
 * - Asked for by holders of policy_exceptions.request (or asset
 *   managers), against the rule that governs the holder and category; a
 *   rule that allows no exceptions refuses the request.
 * - Decided by holders of policy_exceptions.approve, never by whoever
 *   asked; a designated approver, if named, is the only one who decides.
 *   logbook.manage alone does not approve (brief §6).
 * - An approved exception authorizes one allocation over the limit within
 *   its dates (AllocationPolicy); an expired or revoked one authorizes
 *   nothing and flags the allocation made under it.
 */
final class PolicyExceptions
{
    public const REQUEST = 'logbook.policy_exceptions.request';

    public const APPROVE = 'logbook.policy_exceptions.approve';

    public static function requests(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::REQUEST) || $member->can('logbook.assets.manage');
    }

    public static function approves(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::APPROVE);
    }

    /** @return Builder<PolicyException> */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        $query = PolicyException::query();
        if (self::approves($member) || AllocationPolicy::manages($member) || $member->can('logbook.assets.manage')
            || $member->can('logbook.reports.view') || $member->can('logbook.audit.view')) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->where('requested_by', $member->id)
            ->orWhere(fn (Builder $h) => $h->where('holder_type', 'user')->where('holder_id', $member->id)));
    }

    /**
     * @param  array<string, mixed>  $data  holder_type, holder_id, category_id, log_resource_id, justification, effective_from, expires_on, approver_id
     */
    public static function request(array $data, User $by): PolicyException
    {
        abort_unless(self::requests(), 403, 'You cannot ask for policy exceptions.');
        $type = is_string($data['holder_type'] ?? null) ? $data['holder_type'] : '';
        $holder = is_string($data['holder_id'] ?? null) ? $data['holder_id'] : '';
        $errors = [];
        $valid = match ($type) {
            'user' => WorkspaceMember::query()->ofUser($holder)->exists(),
            'person' => Person::query()->whereKey($holder)->whereNull('user_id')->exists(),
            default => false,
        };
        if (! $valid) {
            $errors['holder_id'] = 'Choose the member or person the exception is for.';
        }
        $resource = is_string($data['log_resource_id'] ?? null) && $data['log_resource_id'] !== ''
            ? LogResource::query()->where('kind', 'asset')->find($data['log_resource_id']) : null;
        if (is_string($data['log_resource_id'] ?? null) && $data['log_resource_id'] !== '' && $resource === null) {
            $errors['log_resource_id'] = 'Choose an asset of the register.';
        }
        $categoryId = $resource->category_id ?? (is_string($data['category_id'] ?? null) ? $data['category_id'] : null);
        $category = $categoryId !== null ? ResourceCategory::query()->find($categoryId) : null;
        if ($category === null) {
            $errors['category_id'] = 'Choose the asset category.';
        }
        $justification = is_string($data['justification'] ?? null) ? trim($data['justification']) : '';
        if (mb_strlen($justification) < 10) {
            $errors['justification'] = 'Explain why the exception is needed (at least a sentence).';
        }
        $from = self::day($data['effective_from'] ?? null) ?? Assignments::today();
        $until = self::day($data['expires_on'] ?? null);
        if ($until === null) {
            $errors['expires_on'] = 'Give the expiry or review date.';
        } elseif ($until < $from) {
            $errors['expires_on'] = 'It cannot expire before it starts.';
        }
        $approver = is_string($data['approver_id'] ?? null) && $data['approver_id'] !== '' ? $data['approver_id'] : null;
        if ($approver !== null && ($approver === $by->id || ! WorkspaceMember::query()->ofUser($approver)->exists()
            || ! (Member::of($approver)?->can(self::APPROVE) ?? false))) {
            $errors['approver_id'] = 'Choose another member who approves policy exceptions.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $rule = AllocationPolicy::governing((string) $category?->id, $type, $holder, $from);
        if ($rule === null) {
            throw ValidationException::withMessages(['category_id' => 'No allocation rule limits this category for them: no exception is needed.']);
        }
        if (! $rule->allow_exceptions) {
            throw ValidationException::withMessages(['category_id' => "Rule \"{$rule->name}\" allows no exceptions."]);
        }

        return DB::transaction(function () use ($rule, $category, $type, $holder, $resource, $justification, $from, $until, $approver, $by) {
            $exception = PolicyException::query()->create([
                'reference' => References::next('policy_exception', 'PEX'),
                'rule_id' => $rule->id, 'category_id' => $category?->id, 'holder_type' => $type, 'holder_id' => $holder,
                'log_resource_id' => $resource?->id, 'justification' => mb_substr($justification, 0, 5000),
                'status' => 'pending', 'effective_from' => $from, 'expires_on' => $until,
                'requested_by' => $by->id, 'approver_id' => $approver,
            ]);
            AuditTrail::record('policy_exception.requested', $exception, $by, [
                'reference' => $exception->reference, 'holder' => AllocationPolicy::holderName($type, $holder),
                'rule' => $rule->name, 'version' => $rule->version, 'from' => $from, 'until' => $until,
            ]);
            Notifications::later(self::class, 'notify', [$exception->id, $by->id, 'exception.requested']);

            return $exception;
        });
    }

    public static function approve(PolicyException $exception, User $by, ?string $note): PolicyException
    {
        return self::decide($exception, $by, 'approved', self::text($note));
    }

    public static function reject(PolicyException $exception, User $by, ?string $note): PolicyException
    {
        return self::decide($exception, $by, 'rejected', self::text($note) ?? throw ValidationException::withMessages(['decision_note' => 'Say why it is rejected.']));
    }

    /** An approver takes an approved exception back; its allocation is flagged, not ended. */
    public static function revoke(PolicyException $exception, User $by, ?string $reason): PolicyException
    {
        abort_unless(self::approves(), 403, 'Only policy exception approvers revoke exceptions.');
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['revoke_reason' => 'Say why it is revoked.']);

        return DB::transaction(function () use ($exception, $by, $reason) {
            $exception = PolicyException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
            if ($exception->status !== 'approved') {
                throw ValidationException::withMessages(['exception' => 'Only an approved exception can be revoked.']);
            }
            $exception->forceFill(['status' => 'revoked', 'revoked_by' => $by->id, 'revoked_at' => now(), 'revoke_reason' => $reason])->save();
            $flagged = AllocationPolicy::flagAllocations($exception, "Policy exception {$exception->reference} revoked: return or regularize the asset.");
            AuditTrail::record('policy_exception.revoked', $exception, $by, ['reference' => $exception->reference, 'reason' => $reason, 'flagged' => $flagged]);
            Notifications::later(self::class, 'notify', [$exception->id, $by->id, 'exception.revoked']);

            return $exception;
        });
    }

    /** The requester withdraws one still pending. */
    public static function cancel(PolicyException $exception, User $by): PolicyException
    {
        abort_unless($exception->requested_by === $by->id, 403, 'Only whoever asked withdraws it.');
        if ($exception->status !== 'pending') {
            throw ValidationException::withMessages(['exception' => 'Only a pending request can be withdrawn.']);
        }
        $exception->forceFill(['status' => 'cancelled'])->save();
        AuditTrail::record('policy_exception.cancelled', $exception, $by, ['reference' => $exception->reference]);

        return $exception;
    }

    /** Closes an approved one whose allocation has ended (the need is over). */
    public static function close(PolicyException $exception, User $by): PolicyException
    {
        abort_unless(self::approves() || $exception->requested_by === $by->id, 403);
        if ($exception->status !== 'approved') {
            throw ValidationException::withMessages(['exception' => 'Only an approved exception can be closed.']);
        }
        $open = ResourceAssignment::query()->where('policy_exception_id', $exception->id)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', Assignments::today()))->exists();
        if ($open) {
            throw ValidationException::withMessages(['exception' => 'An asset is still held under it: end that custody first.']);
        }
        $exception->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
        AuditTrail::record('policy_exception.closed', $exception, $by, ['reference' => $exception->reference]);

        return $exception;
    }

    public static function notify(string $exceptionId, ?string $actorId, string $event): void
    {
        $exception = PolicyException::query()->with('category:id,name')->find($exceptionId);
        if ($exception === null) {
            return;
        }
        $holder = AllocationPolicy::holderName($exception->holder_type, $exception->holder_id);
        $recipients = match ($event) {
            'exception.requested' => $exception->approver_id !== null ? [$exception->approver_id] : Notifications::holders(self::APPROVE),
            'exception.expiring', 'exception.expired' => [$exception->requested_by, ...Notifications::holders(self::APPROVE)],
            default => [$exception->requested_by],
        };
        $title = match ($event) {
            'exception.requested' => "{$exception->reference}: policy exception for {$holder} to decide",
            'exception.approved' => "{$exception->reference} approved until {$exception->expires_on->toDateString()}",
            'exception.rejected' => "{$exception->reference} rejected",
            'exception.revoked' => "{$exception->reference} revoked: the asset held under it needs resolving",
            'exception.expiring' => "{$exception->reference} expires on {$exception->expires_on->toDateString()}",
            default => "{$exception->reference} expired: the asset held under it needs resolving",
        };
        foreach (array_unique(array_map('strval', $recipients)) as $userId) {
            Notifications::tell($userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title, 'body' => ($exception->category->name ?? '').' · '.$holder,
                'subject_type' => 'policy_exception', 'subject_id' => $exception->id, 'link' => 'policy-exceptions',
                'dedupe' => "policy_exception:{$exception->id}:{$event}",
                'email' => in_array($event, ['exception.requested', 'exception.expired', 'exception.revoked'], true),
            ], null, $actorId);
        }
    }

    /** @return array<string, mixed> */
    public static function present(PolicyException $exception, ?Member $member = null): array
    {
        $member ??= Member::current();
        $today = Assignments::today();
        $status = $exception->displayStatus($today);

        return [
            'id' => $exception->id, 'reference' => $exception->reference,
            'holder' => AllocationPolicy::holderName($exception->holder_type, $exception->holder_id), 'holderType' => $exception->holder_type,
            'category' => $exception->category->name ?? null, 'asset' => $exception->resource?->label(),
            'rule' => $exception->rule->name ?? null, 'ruleVersion' => $exception->rule->version ?? null, 'limit' => $exception->rule->max_active ?? null,
            'justification' => $exception->justification, 'status' => $status,
            'statusLabel' => $status === 'active' ? 'Active' : PolicyException::STATUSES[$status],
            'effectiveFrom' => $exception->effective_from->toDateString(), 'expiresOn' => $exception->expires_on->toDateString(),
            'requestedBy' => $exception->requester->name ?? null, 'requestedAt' => $exception->created_at?->toIso8601String(),
            'approver' => $exception->approver_id !== null ? User::query()->find($exception->approver_id)?->name : null,
            'decidedBy' => $exception->decided_by !== null ? User::query()->find($exception->decided_by)?->name : null,
            'decidedAt' => $exception->decided_at?->toIso8601String(), 'decisionNote' => $exception->decision_note,
            'revokeReason' => $exception->revoke_reason,
            'inUse' => ResourceAssignment::query()->where('policy_exception_id', $exception->id)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->exists(),
            'can' => [
                'decide' => $exception->status === 'pending' && self::approves($member) && $exception->requested_by !== $member->id
                    && ($exception->approver_id === null || $exception->approver_id === $member->id),
                'revoke' => $exception->status === 'approved' && self::approves($member),
                'cancel' => $exception->status === 'pending' && $exception->requested_by === $member->id,
                'close' => $exception->status === 'approved' && (self::approves($member) || $exception->requested_by === $member->id),
            ],
        ];
    }

    private static function decide(PolicyException $exception, User $by, string $to, ?string $note): PolicyException
    {
        abort_unless(self::approves(), 403, 'Only policy exception approvers decide exceptions.');

        return DB::transaction(function () use ($exception, $by, $to, $note) {
            $exception = PolicyException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
            if ($exception->requested_by === $by->id) {
                abort(403, 'Nobody decides their own request.');
            }
            if ($exception->approver_id !== null && $exception->approver_id !== $by->id) {
                abort(403, 'Another approver was designated for this request.');
            }
            if ($exception->status !== 'pending') {
                throw ValidationException::withMessages(['exception' => 'This request is '.mb_strtolower(PolicyException::STATUSES[$exception->status]).'.']);
            }
            if ($to === 'approved' && $exception->expires_on->toDateString() < Assignments::today()) {
                throw ValidationException::withMessages(['exception' => 'Its expiry date has passed: ask again with new dates.']);
            }
            if ($to === 'approved' && ! ($exception->rule->allow_exceptions ?? false)) {
                throw ValidationException::withMessages(['exception' => 'Its rule no longer allows exceptions.']);
            }
            // ADR-0039 D1: configured approval steps; only the last approval approves.
            $context = ['category_id' => $exception->category_id, 'department_id' => AllocationPolicy::profile($exception->holder_type, $exception->holder_id)?->department_id];
            if (! ApprovalFlow::decide('policy_exception', $exception, $by, $to === 'approved', $note, $context)['final']) {
                return $exception;
            }
            $exception->forceFill(['status' => $to, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            AuditTrail::record("policy_exception.{$to}", $exception, $by, ['reference' => $exception->reference, 'note' => $note]);
            Notifications::later(self::class, 'notify', [$exception->id, $by->id, "exception.{$to}"]);

            return $exception;
        });
    }

    private static function text(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : '';

        return $value !== '' ? mb_substr($value, 0, 2000) : null;
    }

    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value)?->toDateString();
    }
}
