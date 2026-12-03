<?php

namespace App\Logbook;

use App\Logbook\Models\ApprovalDecision;
use App\Logbook\Models\ApprovalRule;
use App\Logbook\Models\ResourceCategory;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Configurable approval steps (ADR-0039 D1, brief §11).
 *
 * - Each approval workflow (asset requests, transfers, policy exceptions,
 *   maintenance, disposal) asks decide() when someone approves or rejects.
 *   Without a rule it is one step by anyone holding the workflow's approve
 *   permission, as before.
 * - A rule for the request type, narrowed to an asset category, a
 *   department or a branch (the most specific active one decides), names
 *   one or two steps, each by a named member or by any approver.
 * - Steps are decided by different people; the requester decides none
 *   (each workflow checks that too). Any step rejecting rejects; only the
 *   last approval approves. Each decision is kept (append-only).
 * - The rule also says when a pending request is overdue and whom to
 *   escalate it to (Approvals::escalate).
 */
final class ApprovalFlow
{
    public const TYPES = [
        'asset_request' => 'Asset request', 'transfer' => 'Transfer', 'policy_exception' => 'Policy exception',
        'maintenance' => 'Maintenance', 'disposal' => 'Disposal',
    ];

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can('logbook.manage');
    }

    /**
     * The rule deciding for a request: category before department before
     * branch before one for the whole type.
     *
     * @param  array{category_id?: string|null, department_id?: string|null}  $context
     */
    public static function rule(string $type, array $context): ?ApprovalRule
    {
        $department = $context['department_id'] ?? null;
        $branch = null;
        if ($department !== null) {
            foreach (Departments::all() as $d) {
                if ($d->id === $department) {
                    $branch = $d->branchId;
                }
            }
        }
        $category = $context['category_id'] ?? null;

        return ApprovalRule::query()->where('request_type', $type)->where('active', true)->get()
            ->filter(fn (ApprovalRule $r) => ($r->category_id === null || $r->category_id === $category)
                && ($r->department_id === null || $r->department_id === $department)
                && ($r->branch_id === null || $r->branch_id === $branch))
            ->sortByDesc(fn (ApprovalRule $r) => ($r->category_id !== null ? 4 : 0) + ($r->department_id !== null ? 2 : 0) + ($r->branch_id !== null ? 1 : 0))
            ->first();
    }

    /**
     * Records a decision on the next step. Returns whether it settles the
     * record (rejected, or the last step approved).
     *
     * @param  array{category_id?: string|null, department_id?: string|null}  $context
     * @return array{final: bool, step: int, steps: int}
     */
    public static function decide(string $type, Model $subject, User $by, bool $approve, ?string $note, array $context, ?Model $auditOn = null): array
    {
        $rule = self::rule($type, $context);
        $steps = $rule?->two_steps === true ? 2 : 1;
        $done = ApprovalDecision::query()->where('subject_type', $type)->where('subject_id', $subject->getKey())->where('decision', 'approve')->get();
        $step = $done->count() + 1;
        if ($done->contains('decided_by', $by->id)) {
            throw ValidationException::withMessages(['decision_note' => 'You approved an earlier step: another person decides this one.']);
        }
        $designated = $step === 1 ? $rule?->step1_approver_id : $rule?->step2_approver_id;
        if ($designated !== null && $designated !== $by->id) {
            abort(403, 'This step is for '.Tasks::name($designated).' to decide.');
        }
        ApprovalDecision::query()->create([
            'subject_type' => $type, 'subject_id' => $subject->getKey(), 'rule_id' => $rule?->id, 'step' => $step,
            'decision' => $approve ? 'approve' : 'reject', 'decided_by' => $by->id, 'note' => $note,
        ]);
        $final = ! $approve || $step >= $steps;
        if (! $final) {
            AuditTrail::record(self::auditAction($type), $auditOn ?? $subject, $by, ['step' => $step, 'of' => $steps, 'note' => $note]);
            $next = $rule->step2_approver_id;
            if ($next !== null) {
                Notifications::tell($next, [
                    'category' => 'asset', 'event' => 'approval.step', 'title' => self::TYPES[$type].' waiting for your approval (step 2 of 2)',
                    'subject_type' => $type, 'subject_id' => (string) $subject->getKey(), 'link' => 'approvals',
                    'dedupe' => "approval:{$type}:{$subject->getKey()}:2", 'email' => true,
                ], null, $by->id);
            }
        }

        return ['final' => $final, 'step' => $step, 'steps' => $steps];
    }

    /**
     * Where a pending record stands: the step waiting and who may decide it.
     *
     * @param  array{category_id?: string|null, department_id?: string|null}  $context
     * @return array{step: int, steps: int, waitingFor: string|null, approvedBy: array<int, string>, rule: ApprovalRule|null}
     */
    public static function progress(string $type, string $subjectId, array $context): array
    {
        $rule = self::rule($type, $context);
        $steps = $rule?->two_steps === true ? 2 : 1;
        $done = ApprovalDecision::query()->where('subject_type', $type)->where('subject_id', $subjectId)->where('decision', 'approve')->orderBy('step')->get();
        $step = min($done->count() + 1, $steps);
        $designated = $step === 1 ? $rule?->step1_approver_id : $rule?->step2_approver_id;

        return [
            'step' => $step, 'steps' => $steps, 'waitingFor' => $designated !== null ? Tasks::name($designated) : null,
            'approvedBy' => $done->map(fn (ApprovalDecision $d) => Tasks::name($d->decided_by))->values()->all(), 'rule' => $rule,
        ];
    }

    /**
     * Whether this member may decide the step now waiting (designation and distinct approvers).
     *
     * @param  array{category_id?: string|null, department_id?: string|null}  $context
     */
    public static function mayDecide(string $type, string $subjectId, array $context, string $memberId): bool
    {
        $rule = self::rule($type, $context);
        $done = ApprovalDecision::query()->where('subject_type', $type)->where('subject_id', $subjectId)->where('decision', 'approve')->get();
        if ($done->contains('decided_by', $memberId)) {
            return false;
        }
        $designated = $done->isEmpty() ? $rule?->step1_approver_id : $rule?->step2_approver_id;

        return $designated === null || $designated === $memberId;
    }

    /**
     * @param  array<string, mixed>  $data  request_type, branch_id, department_id, category_id, step1_approver_id, two_steps, step2_approver_id, due_days, escalate_to
     */
    public static function save(?ApprovalRule $rule, array $data, User $by): ApprovalRule
    {
        abort_unless(self::manages(), 403, 'Only Logbook managers configure approval rules.');
        $errors = [];
        $type = is_string($data['request_type'] ?? null) && array_key_exists($data['request_type'], self::TYPES) ? $data['request_type'] : null;
        if ($type === null) {
            $errors['request_type'] = 'Choose what is approved.';
        }
        $member = fn (mixed $id) => is_string($id) && $id !== '' ? $id : null;
        $step1 = $member($data['step1_approver_id'] ?? null);
        $twoSteps = filter_var($data['two_steps'] ?? false, FILTER_VALIDATE_BOOL);
        $step2 = $twoSteps ? $member($data['step2_approver_id'] ?? null) : null;
        $escalate = $member($data['escalate_to'] ?? null);
        foreach (['step1_approver_id' => $step1, 'step2_approver_id' => $step2, 'escalate_to' => $escalate] as $field => $id) {
            if ($id !== null && ! WorkspaceMember::query()->ofUser($id)->exists()) {
                $errors[$field] = 'Choose a member of this workspace.';
            }
        }
        if ($twoSteps && $step1 !== null && $step1 === $step2) {
            $errors['step2_approver_id'] = 'The two steps are decided by different people.';
        }
        $department = $member($data['department_id'] ?? null);
        if ($department !== null && ! array_key_exists($department, Departments::names())) {
            $errors['department_id'] = 'Choose one of the workspace departments.';
        }
        $category = $member($data['category_id'] ?? null);
        if ($category !== null && ! ResourceCategory::query()->whereKey($category)->exists()) {
            $errors['category_id'] = 'Choose a category.';
        }
        $due = filter_var($data['due_days'] ?? 3, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
        if ($due === false) {
            $errors['due_days'] = 'Between 1 and 90 days.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $fields = [
            'request_type' => $type, 'branch_id' => $member($data['branch_id'] ?? null), 'department_id' => $department, 'category_id' => $category,
            'step1_approver_id' => $step1, 'two_steps' => $twoSteps, 'step2_approver_id' => $step2, 'due_days' => (int) $due, 'escalate_to' => $escalate,
            'active' => filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOL),
        ];
        $before = $rule?->only(array_keys($fields));
        if ($rule === null) {
            $rule = ApprovalRule::query()->create([...$fields, 'created_by' => $by->id]);
        } else {
            $rule->forceFill($fields)->save();
        }
        AuditTrail::record($before === null ? 'approval_rule.created' : 'approval_rule.updated', $rule, $by, ['before' => $before, 'after' => $fields]);

        return $rule;
    }

    private static function auditAction(string $type): string
    {
        return match ($type) {
            'transfer', 'disposal' => "resource.{$type}_step_approved",
            default => "{$type}.step_approved",
        };
    }
}
