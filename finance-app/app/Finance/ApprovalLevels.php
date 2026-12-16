<?php

namespace App\Finance;

use App\Models\ApprovalLevel;
use App\Models\ApprovalStep;
use App\Models\BillDraft;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * How many different people approve a journal, a payment or a bill, by
 * amount, and the record of their decisions.
 *
 * With no level set, one approval is needed, as before levels existed. A level
 * says "from this amount up (books' currency), this many approvers" (up to
 * three); the highest level at or below the amount applies. The number is
 * fixed on the document when it is submitted, so changing the levels never
 * moves a document already waiting.
 *
 * Who may approve stays where it was (JournalApprovals, PaymentRequests):
 * never the preparer, and here, never anyone who already approved the same
 * document. Every decision, with its comment, is kept in approval_steps.
 */
class ApprovalLevels
{
    public const JOURNAL = 'journal';

    public const PAYMENT = 'payment';

    public const BILL = 'bill';

    public const SUBJECTS = [self::JOURNAL, self::PAYMENT, self::BILL];

    public const MAX_APPROVERS = 3;

    public function __construct(private readonly Audit $audit) {}

    /**
     * Approvers a document of this amount needs.
     */
    public function required(string $subject, int $amountMinor): int
    {
        $level = ApprovalLevel::query()
            ->where('subject', $subject)
            ->where('min_amount_minor', '<=', $amountMinor)
            ->orderByDesc('min_amount_minor')
            ->first();

        return $level->approvals_required ?? 1;
    }

    /**
     * The levels, lowest first.
     *
     * @return list<array{min_amount_minor: int, approvals_required: int}>
     */
    public function levels(string $subject): array
    {
        return array_values(ApprovalLevel::query()->where('subject', $subject)->orderBy('min_amount_minor')->get()
            ->map(fn (ApprovalLevel $level) => ['min_amount_minor' => $level->min_amount_minor, 'approvals_required' => $level->approvals_required])
            ->all());
    }

    /**
     * Replaces the levels for journals or payments (audited).
     *
     * @param  list<array{min_amount_minor: int, approvals_required: int}>  $levels
     *
     * @throws ValidationException
     */
    public function configure(string $subject, array $levels): void
    {
        $amounts = array_column($levels, 'min_amount_minor');
        if (count($amounts) !== count(array_unique($amounts))) {
            throw ValidationException::withMessages(['levels' => 'Each level starts at a different amount.']);
        }
        foreach ($levels as $index => $level) {
            if ($level['min_amount_minor'] < 0 || $level['approvals_required'] < 1 || $level['approvals_required'] > self::MAX_APPROVERS) {
                throw ValidationException::withMessages(["levels.{$index}" => 'A level starts at zero or more and needs one to '.self::MAX_APPROVERS.' approvers.']);
            }
        }
        usort($levels, fn (array $a, array $b) => $a['min_amount_minor'] <=> $b['min_amount_minor']);

        DB::transaction(function () use ($subject, $levels) {
            $workspace = Workspace::query()->lockForUpdate()->first() ?? throw ValidationException::withMessages(['levels' => 'This organization is not set up yet.']);
            $before = $this->levels($subject);
            ApprovalLevel::query()->where('subject', $subject)->delete();
            foreach ($levels as $level) {
                ApprovalLevel::query()->create(['subject' => $subject] + $level);
            }
            $this->audit->record('approval_rules.levels_changed', $workspace, ['subject' => $subject, 'levels' => $before], ['subject' => $subject, 'levels' => $levels]);
        });
    }

    /**
     * Records a decision on a document (inside the caller's transaction).
     */
    public function record(JournalDraft|PaymentRequest|BillDraft $document, string $decision, User $by, ?string $comment = null, ?string $onBehalfOf = null): ApprovalStep
    {
        return ApprovalStep::query()->create([
            'subject_type' => self::typeOf($document),
            'subject_id' => $document->id,
            'decided_by' => $by->id,
            'decision' => $decision,
            'comment' => $comment === null || trim($comment) === '' ? null : mb_substr(trim($comment), 0, 500),
            'on_behalf_of' => $onBehalfOf,
        ]);
    }

    /**
     * Who has approved the document so far: those who approved, and those an
     * approval was given for under a delegation (neither approves it again).
     *
     * @return list<string> user ids
     */
    public static function approverIds(JournalDraft|PaymentRequest|BillDraft $document): array
    {
        // Lists load the steps once (with('approvalSteps')); a single document asks the database.
        $steps = $document->relationLoaded('approvalSteps') ? $document->approvalSteps : $document->approvalSteps()->get();

        return array_values(array_unique($steps->where('decision', ApprovalStep::APPROVED)
            ->flatMap(fn (ApprovalStep $step) => array_filter([$step->decided_by, $step->on_behalf_of]))
            ->all()));
    }

    /**
     * Approvals given so far (one per decision, whoever it was given for).
     */
    public static function given(JournalDraft|PaymentRequest|BillDraft $document): int
    {
        $steps = $document->relationLoaded('approvalSteps') ? $document->approvalSteps : $document->approvalSteps()->get();

        return $steps->where('decision', ApprovalStep::APPROVED)->count();
    }

    /**
     * The document's decisions, oldest first, as the pages show them (load
     * approvalSteps.decider and approvalSteps.delegator for lists).
     *
     * @return array{required: int, given: int, steps: list<array{by: string, decision: string, comment: string|null, onBehalfOf: string|null, at: string}>}
     */
    public static function progress(JournalDraft|PaymentRequest|BillDraft $document): array
    {
        $steps = $document->relationLoaded('approvalSteps') ? $document->approvalSteps : $document->approvalSteps()->with(['decider', 'delegator'])->get();

        return [
            'required' => $document->approvals_required,
            'given' => $steps->where('decision', ApprovalStep::APPROVED)->count(),
            'steps' => array_values($steps->map(fn (ApprovalStep $step) => [
                'by' => $step->decider->name,
                'decision' => $step->decision,
                'comment' => $step->comment,
                'onBehalfOf' => $step->delegator?->name,
                'at' => $step->created_at->toIso8601String(),
            ])->all()),
        ];
    }

    public static function typeOf(JournalDraft|PaymentRequest|BillDraft $document): string
    {
        return match (true) {
            $document instanceof JournalDraft => 'journal_draft',
            $document instanceof BillDraft => 'bill_draft',
            default => 'payment_request',
        };
    }
}
