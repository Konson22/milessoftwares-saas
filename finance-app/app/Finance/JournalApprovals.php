<?php

namespace App\Finance;

use App\Models\ApprovalDelegation;
use App\Models\ApprovalStep;
use App\Models\Journal;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use App\Models\RecurringJournal;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Maker-checker for manual journals, which the organization turns on (from
 * an amount up, or for all). A journal that needs approval waits as a draft,
 * outside the ledger, until someone else holding finance.journals.approve
 * approves it: then it posts, dated as entered, with its preparer as the
 * creator and the approver recorded. Nobody approves their own entry, owners
 * included.
 *
 * A journal that takes money out of a bank from the payment approval limit
 * up does not post here: it goes on to payment approval and disbursement like
 * any other payment (PaymentRequests), since approving journals is not
 * approving payments.
 *
 * A recurring journal is approved once each time it is added or changed;
 * until then it does not post (RecurringJournals). One that takes money out of
 * a bank from the limit up needs a payment approver instead: a journal
 * approver's approval does not count as permission to pay.
 *
 * Journals from documents (invoices, bills, payments, banking) and products'
 * events are not held: the documents are their own record. Money leaving a
 * bank account has its own approval (PaymentPolicy, PaymentRequests).
 */
class JournalApprovals
{
    public const PERMISSION = 'finance.journals.approve';

    public function __construct(
        private readonly Ledger $ledger,
        private readonly Periods $periods,
        private readonly DocumentNumbers $numbers,
        private readonly PaymentPolicy $payments,
        private readonly PaymentRequests $requests,
        private readonly Audit $audit,
        private readonly ApprovalLevels $levels,
    ) {}

    /**
     * Whether a manual journal of this total needs approval.
     */
    public function required(int $totalMinor): bool
    {
        $workspace = Workspace::current();
        if ($workspace === null || ! $workspace->journal_approval) {
            return false;
        }

        return $workspace->journal_approval_threshold_minor === null || $totalMinor >= $workspace->journal_approval_threshold_minor;
    }

    /**
     * Whether these stored lines take money out of a bank or cash account
     * while payments are held. $reverses counts the journal's own reversal.
     *
     * @param  list<array{account_id: string, debit_minor: int, credit_minor: int}>  $lines
     * @param  list<string>|null  $bankIds  when already known, for many templates in a row
     */
    public function heldAsPayment(array $lines, bool $reverses = false, ?array $bankIds = null): bool
    {
        $out = $this->payments->bankOutflow($lines, $reverses, $bankIds);

        return $out > 0 && $this->payments->holdsDirect($out);
    }

    /**
     * Turns approval on (for all, or from $thresholdMinor up) or off.
     * Turning it off leaves drafts waiting; they can still be approved.
     *
     * @throws ValidationException before the workspace is provisioned
     */
    public function configure(bool $enabled, ?int $thresholdMinor): Workspace
    {
        $workspace = Workspace::current() ?? throw ValidationException::withMessages(['journal_approval' => 'This organization is not set up yet.']);

        return DB::transaction(function () use ($workspace, $enabled, $thresholdMinor) {
            $before = ['enabled' => $workspace->journal_approval, 'threshold_minor' => $workspace->journal_approval_threshold_minor];
            $workspace->forceFill([
                'journal_approval' => $enabled,
                'journal_approval_threshold_minor' => $enabled ? $thresholdMinor : null,
            ])->save();
            $this->audit->record('approval_rules.journals_changed', $workspace, $before, ['enabled' => $enabled, 'threshold_minor' => $workspace->journal_approval_threshold_minor]);

            return $workspace;
        });
    }

    /**
     * Holds a manual journal for approval. It is checked as if it were
     * posted now, so a draft that could never post is refused at once.
     *
     * @param  list<array{account_id: string, debit_minor: int, credit_minor: int, description: string|null, cost_centre_id: string|null, project_id: string|null}>  $lines
     *
     * @throws ValidationException
     */
    public function submit(CarbonImmutable $date, string $memo, array $lines, User $by, ?JournalDraft $corrects = null): JournalDraft
    {
        $this->ledger->check(StoredLines::toLedger($lines), requireDimensions: true);
        $this->periods->postingDate($date);

        return DB::transaction(function () use ($date, $memo, $lines, $by, $corrects) {
            if ($corrects !== null) {
                $this->correctable($corrects, $by);
            }
            $draft = JournalDraft::query()->create([
                'corrects_id' => $corrects?->id,
                'number' => $this->numbers->next('journal_draft', 'JD', 5),
                'entry_date' => $date,
                'memo' => $memo,
                'lines' => $lines,
                'total_minor' => StoredLines::total($lines),
                'status' => JournalDraft::PENDING,
                'approvals_required' => $this->levels->required(ApprovalLevels::JOURNAL, StoredLines::total($lines)),
                'submitted_by' => $by->id,
                'policy' => $this->payments->snapshot(),
            ]);
            $this->audit->record('journal_draft.submitted', $draft, null, ['total_minor' => $draft->total_minor, 'entry_date' => $date->toDateString()] + ($corrects === null ? [] : ['corrects' => $corrects->number]), $by);

            return $draft;
        });
    }

    /**
     * Records the approval. Once it has all the approvals it needs
     * (ApprovalLevels), posts the draft, or passes it on to payment approval
     * when it takes money out of a bank while payments are held; until then it
     * keeps waiting and is returned as it is.
     *
     * @throws ValidationException when it is not waiting, is the approver's own or already approved by them, or no longer posts (a locked month, a closed account)
     */
    public function approve(JournalDraft $draft, User $by, ?string $comment = null, ?ApprovalDelegation $delegation = null): Journal|PaymentRequest|JournalDraft
    {
        return DB::transaction(function () use ($draft, $by, $comment, $delegation) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by === $by->id) {
                throw ValidationException::withMessages(['draft' => "{$locked->number} is your own entry: someone else approves it."]);
            }
            $approvers = ApprovalLevels::approverIds($locked);
            if (in_array($by->id, $approvers, true)) {
                throw ValidationException::withMessages(['draft' => "You already approved {$locked->number}: another person gives the next approval."]);
            }
            // In someone's place (Delegations): they are held to the same rules, checked again under the lock.
            if ($delegation !== null && ($delegation->delegator_id === $locked->submitted_by || in_array($delegation->delegator_id, $approvers, true))) {
                throw ValidationException::withMessages(['draft' => "{$delegation->delegator->name} entered or already approved {$locked->number}: nobody approves it in their place."]);
            }
            $behalf = $delegation === null ? [] : ['on_behalf_of' => $delegation->delegator->name, 'delegation_id' => $delegation->id];

            $given = ApprovalLevels::given($locked) + 1;
            if ($given < $locked->approvals_required) {
                // The draft goes nowhere until the last approval; it is checked again then.
                $this->ledger->check(StoredLines::toLedger($locked->lines), requireDimensions: true, date: $locked->entry_date);
                $this->levels->record($locked, ApprovalStep::APPROVED, $by, $comment, $delegation?->delegator_id);
                $this->audit->record('journal_draft.approval_given', $locked, null, ['approvals' => $given, 'of' => $locked->approvals_required] + $behalf, $by);

                return $locked;
            }
            $this->levels->record($locked, ApprovalStep::APPROVED, $by, $comment, $delegation?->delegator_id);

            if ($this->heldAsPayment($locked->lines)) {
                $request = $this->requests->holdJournal($locked->entry_date, $locked->memo, $locked->lines, $locked->submitter, $locked->number);
                $locked->forceFill(['status' => JournalDraft::APPROVED, 'reviewed_by' => $by->id, 'reviewed_at' => now()])->save();
                $this->audit->record('journal_draft.approved', $locked, ['status' => JournalDraft::PENDING], ['status' => JournalDraft::APPROVED, 'payment_request' => $request->number] + $behalf, $by);

                return $request;
            }

            $journal = $this->ledger->post($locked->entry_date, $locked->memo, StoredLines::toLedger($locked->lines), [
                'require_dimensions' => true,
                'source_reference' => $locked->number,
            ], $locked->submitter);
            $journal->forceFill(['approved_by' => $by->id, 'approved_at' => now()])->save();

            $locked->forceFill(['status' => JournalDraft::APPROVED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'journal_id' => $journal->id])->save();
            $this->audit->record('journal_draft.approved', $locked, ['status' => JournalDraft::PENDING], ['status' => JournalDraft::APPROVED, 'journal' => $journal->number] + $behalf, $by);

            return $journal;
        });
    }

    /**
     * @throws ValidationException when it is not waiting, or is the reviewer's own (withdraw it instead)
     */
    public function reject(JournalDraft $draft, string $reason, User $by): JournalDraft
    {
        return DB::transaction(function () use ($draft, $reason, $by) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by === $by->id) {
                throw ValidationException::withMessages(['draft' => "{$locked->number} is your own entry: withdraw it instead."]);
            }

            $this->levels->record($locked, ApprovalStep::REJECTED, $by, $reason);
            $locked->forceFill(['status' => JournalDraft::REJECTED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $reason])->save();
            $this->audit->record('journal_draft.rejected', $locked, ['status' => JournalDraft::PENDING], ['status' => JournalDraft::REJECTED, 'note' => $reason], $by);

            return $locked;
        });
    }

    /**
     * Sends the draft back to whoever entered it, with what to correct. It is
     * closed as it is (never edited); they enter the corrected journal again,
     * which names it (corrects_id) and goes through approval afresh.
     *
     * @throws ValidationException when it is not waiting, or is the reviewer's own
     */
    public function returnForCorrection(JournalDraft $draft, string $note, User $by): JournalDraft
    {
        return DB::transaction(function () use ($draft, $note, $by) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by === $by->id) {
                throw ValidationException::withMessages(['draft' => "{$locked->number} is your own entry: withdraw it instead."]);
            }

            $this->levels->record($locked, ApprovalStep::RETURNED, $by, $note);
            $locked->forceFill(['status' => JournalDraft::RETURNED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note])->save();
            $this->audit->record('journal_draft.returned', $locked, ['status' => JournalDraft::PENDING], ['status' => JournalDraft::RETURNED, 'note' => $note], $by);

            return $locked;
        });
    }

    /**
     * Whether $by may enter a correction of $returned: theirs, returned, and
     * not corrected already.
     *
     * @throws ValidationException
     */
    public function correctable(JournalDraft $returned, User $by): void
    {
        // Locked inside a transaction, so two submissions cannot both correct it.
        $returned = JournalDraft::query()->whereKey($returned->id)->lockForUpdate()->firstOrFail();
        if ($returned->status !== JournalDraft::RETURNED || $returned->submitted_by !== $by->id) {
            throw ValidationException::withMessages(['corrects' => "Only the person who entered {$returned->number} corrects it, once it is returned."]);
        }
        if (JournalDraft::query()->where('corrects_id', $returned->id)->exists()) {
            throw ValidationException::withMessages(['corrects' => "{$returned->number} has already been corrected."]);
        }
    }

    /**
     * Takes back one's own draft while it waits.
     *
     * @throws ValidationException
     */
    public function withdraw(JournalDraft $draft, User $by): JournalDraft
    {
        return DB::transaction(function () use ($draft, $by) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by !== $by->id) {
                throw ValidationException::withMessages(['draft' => "Only the person who entered {$locked->number} can withdraw it."]);
            }

            $locked->forceFill(['status' => JournalDraft::WITHDRAWN, 'reviewed_by' => $by->id, 'reviewed_at' => now()])->save();
            $this->audit->record('journal_draft.withdrawn', $locked, ['status' => JournalDraft::PENDING], ['status' => JournalDraft::WITHDRAWN], $by);

            return $locked;
        });
    }

    /**
     * Whether the recurring journal may post: approved since it was last
     * changed, or not needing approval for its amount. One that takes money
     * out of a bank while payments are held needs a payment approver's.
     *
     * @param  list<string>|null  $bankIds  when already known, for many templates in a row
     */
    public function recurringCleared(RecurringJournal $template, ?array $bankIds = null): bool
    {
        if ($this->recurringHeldAsPayment($template, $bankIds)) {
            return $template->approved_for_payment;
        }

        return $template->approved_at !== null || ! $this->required(StoredLines::total($template->lines));
    }

    /**
     * @param  list<string>|null  $bankIds  when already known, for many templates in a row
     */
    public function recurringHeldAsPayment(RecurringJournal $template, ?array $bankIds = null): bool
    {
        return $this->heldAsPayment($template->lines, $template->reverses, $bankIds);
    }

    /**
     * The permission that approves this recurring journal.
     *
     * @param  list<string>|null  $bankIds  when already known, for many templates in a row
     */
    public function recurringApprovedBy(RecurringJournal $template, ?array $bankIds = null): string
    {
        return $this->recurringHeldAsPayment($template, $bankIds) ? 'finance.payments.approve' : self::PERMISSION;
    }

    /**
     * Approves a recurring journal as it stands.
     *
     * @throws ValidationException when it is the approver's own, already approved, or theirs to leave to a payment approver
     */
    public function approveRecurring(RecurringJournal $template, User $by): RecurringJournal
    {
        return DB::transaction(function () use ($template, $by) {
            $locked = RecurringJournal::query()->whereKey($template->id)->lockForUpdate()->firstOrFail();
            $held = $this->recurringHeldAsPayment($locked);
            if ($held ? $locked->approved_for_payment : $locked->approved_at !== null) {
                throw ValidationException::withMessages(['approve' => "“{$locked->name}” is already approved."]);
            }
            if (! $by->can($this->recurringApprovedBy($locked))) {
                throw ValidationException::withMessages(['approve' => $held
                    ? "“{$locked->name}” takes money out of a bank: a payment approver approves it."
                    : "“{$locked->name}” is a journal: a journal approver approves it."]);
            }
            if (($locked->updated_by ?? $locked->created_by) === $by->id) {
                throw ValidationException::withMessages(['approve' => "You set up or last changed “{$locked->name}”: someone else approves it."]);
            }

            $locked->forceFill(['approved_by' => $by->id, 'approved_at' => now(), 'approved_for_payment' => $held])->save();
            $this->audit->record('recurring_journal.approved', $locked, null, ['as_payment' => $held, 'total_minor' => StoredLines::total($locked->lines), 'frequency' => $locked->frequency], $by);

            return $locked;
        });
    }

    private function pending(JournalDraft $draft): JournalDraft
    {
        $locked = JournalDraft::query()->with('submitter')->whereKey($draft->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== JournalDraft::PENDING) {
            throw ValidationException::withMessages(['draft' => "{$locked->number} is no longer waiting for approval."]);
        }

        return $locked;
    }
}
