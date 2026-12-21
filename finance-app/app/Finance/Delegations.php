<?php

namespace App\Finance;

use App\Models\ApprovalDelegation;
use App\Models\BillDraft;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Delegated approval: an approver away for a while lets another member
 * approve in their place, between two dates, up to an optional amount, for a
 * stated reason. A delegation covers payment requests (from a holder of
 * finance.payments.approve), manual journals (finance.journals.approve) or
 * supplier bills held for approval (finance.bills.approve).
 *
 * The delegate approves under every rule an approver does (nobody approves
 * a document they prepared or reviewed, or pays one they approved), and each
 * approval says on whose behalf; the person it was given for counts as having
 * approved, so neither of them approves the same document again. Delegations,
 * revocations and approvals made under them are audited. A delegate cannot
 * pass the delegation on, and a delegation does not override a budget (that
 * stays with those who set budgets).
 */
class Delegations
{
    public const PAYMENT = 'payment';

    public const JOURNAL = 'journal';

    public const BILL = 'bill';

    /** What each kind of delegation hands over: the permission the delegator must hold. */
    public const SCOPES = [self::PAYMENT => 'finance.payments.approve', self::JOURNAL => JournalApprovals::PERMISSION, self::BILL => BillApprovals::PERMISSION];

    /** Payment approval: the delegations made before journals could be delegated. */
    public const PERMISSION = self::SCOPES[self::PAYMENT];

    /** The longest one delegation may run, in days. */
    public const MAX_DAYS = 90;

    public function __construct(
        private readonly Audit $audit,
        private readonly PlatformApi $platform,
        private readonly CurrentTenant $tenant,
    ) {}

    /**
     * @throws ValidationException
     */
    public function create(User $delegator, User $delegate, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?int $maxMinor, string $reason, string $scope = self::PAYMENT): ApprovalDelegation
    {
        $permission = self::SCOPES[$scope] ?? throw ValidationException::withMessages(['scope' => 'Choose payments, journals or bills.']);
        if (! $delegator->can($permission)) {
            throw ValidationException::withMessages(['delegate' => 'Only an approver can delegate approval.']);
        }
        if ($delegate->id === $delegator->id) {
            throw ValidationException::withMessages(['delegate' => 'Choose someone else.']);
        }
        if ($startsOn->lessThan(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['starts_on' => 'A delegation cannot start in the past.']);
        }
        if ($endsOn->lessThan($startsOn)) {
            throw ValidationException::withMessages(['ends_on' => 'It must end on or after the day it starts.']);
        }
        if ($startsOn->diffInDays($endsOn) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['ends_on' => 'A delegation runs '.self::MAX_DAYS.' days at most; make a new one after.']);
        }
        if ($maxMinor !== null && $maxMinor <= 0) {
            throw ValidationException::withMessages(['max' => 'The limit must be more than zero, or blank for none.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why, for the audit trail.']);
        }

        return DB::transaction(function () use ($delegator, $delegate, $startsOn, $endsOn, $maxMinor, $reason, $scope) {
            $delegation = ApprovalDelegation::query()->create([
                'scope' => $scope,
                'delegator_id' => $delegator->id,
                'delegate_id' => $delegate->id,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'max_minor' => $maxMinor,
                'reason' => mb_substr(trim($reason), 0, 255),
            ]);
            $this->audit->record('delegation.created', $delegation, null, [
                'scope' => $scope,
                'from' => $delegator->name,
                'to' => $delegate->name,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'max_minor' => $maxMinor,
                'reason' => $delegation->reason,
            ], $delegator);

            return $delegation;
        });
    }

    /**
     * Ends it now. The delegator, or anyone who sets the approval rules, may.
     *
     * @throws ValidationException
     */
    public function revoke(ApprovalDelegation $delegation, User $by): ApprovalDelegation
    {
        if ($delegation->delegator_id !== $by->id && ! $by->can('finance.approvals.configure')) {
            throw ValidationException::withMessages(['delegation' => 'Only the person who delegated can revoke it.']);
        }
        if ($delegation->revoked_at !== null) {
            throw ValidationException::withMessages(['delegation' => 'It is already revoked.']);
        }

        return DB::transaction(function () use ($delegation, $by) {
            $delegation->forceFill(['revoked_by' => $by->id, 'revoked_at' => now()])->save();
            $this->audit->record('delegation.revoked', $delegation, null, ['to' => $delegation->delegate->name], $by);

            return $delegation;
        });
    }

    /**
     * The delegation under which $user may approve $document today, if any:
     * of its kind, in force, not from the document's preparer (or reviewer),
     * not from someone who already approved it, and covering its amount in
     * the books' currency. With $verify, the delegator must also still hold
     * approval on the platform (asked when the approval is made, not when a
     * list is drawn).
     *
     * @throws ValidationException when the platform cannot be reached to verify
     */
    public function covering(User $user, PaymentRequest|JournalDraft|BillDraft $document, bool $verify = false): ?ApprovalDelegation
    {
        $today = CarbonImmutable::today();
        [$scope, $preparer, $reviewer, $amount] = match (true) {
            $document instanceof PaymentRequest => [self::PAYMENT, $document->prepared_by, $document->reviewed_by, $document->books_minor],
            $document instanceof BillDraft => [self::BILL, $document->submitted_by, null, $document->total_minor],
            default => [self::JOURNAL, $document->submitted_by, null, $document->total_minor],
        };
        $approvers = ApprovalLevels::approverIds($document);

        return ApprovalDelegation::query()
            ->with('delegator')
            ->where('scope', $scope)
            ->where('delegate_id', $user->id)
            ->whereNull('revoked_at')
            ->whereDate('starts_on', '<=', $today)
            ->whereDate('ends_on', '>=', $today)
            ->orderBy('created_at')
            ->get()
            ->first(fn (ApprovalDelegation $delegation) => $delegation->delegator_id !== $preparer
                && $delegation->delegator_id !== $reviewer
                && ! in_array($delegation->delegator_id, $approvers, true)
                && ($delegation->max_minor === null || $amount <= $delegation->max_minor)
                && (! $verify || $this->stillApproves($delegation->delegator_id, self::SCOPES[$scope])));
    }

    /**
     * Current and coming delegations of this kind the member gave or
     * received; all of them for those who set the approval rules.
     *
     * @return list<array{id: string, from: string, to: string, startsOn: string, endsOn: string, maxMinor: int|null, reason: string, toMe: bool, canRevoke: bool}>
     */
    public function listFor(User $user, string $scope): array
    {
        $all = $user->can('finance.approvals.configure');

        return array_values(ApprovalDelegation::query()->with(['delegator', 'delegate'])
            ->where('scope', $scope)
            ->whereNull('revoked_at')->whereDate('ends_on', '>=', CarbonImmutable::today())
            ->when(! $all, fn ($query) => $query->where(fn ($query) => $query->where('delegator_id', $user->id)->orWhere('delegate_id', $user->id)))
            ->orderBy('starts_on')->get()
            ->map(fn (ApprovalDelegation $delegation) => [
                'id' => $delegation->id,
                'from' => $delegation->delegator->name,
                'to' => $delegation->delegate->name,
                'startsOn' => $delegation->starts_on->toDateString(),
                'endsOn' => $delegation->ends_on->toDateString(),
                'maxMinor' => $delegation->max_minor,
                'reason' => $delegation->reason,
                'toMe' => $delegation->delegate_id === $user->id,
                'canRevoke' => $all || $delegation->delegator_id === $user->id,
            ])->all());
    }

    /**
     * Whether a member (not necessarily the one signed in) still holds the
     * approval permission now, by the platform's word.
     *
     * @throws ValidationException when the platform cannot be reached
     */
    public function stillApproves(string $userId, string $permission = self::PERMISSION): bool
    {
        try {
            $access = $this->platform->effectiveAccess((string) $this->tenant->id(), $userId);
        } catch (NotVisible) {
            return false;
        } catch (PlatformUnavailable) {
            throw ValidationException::withMessages(['request' => 'The platform could not be reached to check the delegation; try again.']);
        }

        return $access->allowed && ($access->isOwner || $access->has($permission));
    }
}
