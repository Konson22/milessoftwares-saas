<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalStep;
use App\Models\Bill;
use App\Models\BillDraft;
use App\Models\DimensionValue;
use App\Models\Supplier;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bill approval, the usual way: when the organization turns it on (for all
 * bills, or from an amount up), a bill entered by hand waits as a draft until
 * someone else holding finance.bills.approve approves it. Until then it is not
 * in the books, payables, ageing, budget figures or the supplier's statement,
 * and cannot be paid. The last approval records it as a bill (Payables), dated
 * as entered, with whoever entered it as its creator and the approver named
 * on its journal; budget control is checked then, with the approver giving
 * any override. Approval levels (ApprovalLevels::BILL) set how many different
 * people approve. Nobody approves their own bill, owners included.
 *
 * Bills from products arrive as events and are their own record: not held.
 */
class BillApprovals
{
    public const PERMISSION = 'finance.bills.approve';

    public function __construct(
        private readonly Payables $payables,
        private readonly Periods $periods,
        private readonly DocumentNumbers $numbers,
        private readonly Audit $audit,
        private readonly ApprovalLevels $levels,
    ) {}

    /**
     * Whether a bill of this total (books' currency, tax included) waits for approval.
     */
    public function required(int $totalMinor): bool
    {
        $workspace = Workspace::current();
        if ($workspace === null || ! $workspace->bill_approval) {
            return false;
        }

        return $workspace->bill_approval_threshold_minor === null || $totalMinor >= $workspace->bill_approval_threshold_minor;
    }

    /**
     * Turns approval on (for all, or from $thresholdMinor up) or off. Turning
     * it off leaves drafts waiting; they can still be approved.
     *
     * @throws ValidationException before the workspace is provisioned
     */
    public function configure(bool $enabled, ?int $thresholdMinor): Workspace
    {
        return DB::transaction(function () use ($enabled, $thresholdMinor) {
            $workspace = Workspace::query()->lockForUpdate()->first() ?? throw ValidationException::withMessages(['bill_approval' => 'This organization is not set up yet.']);
            $before = ['enabled' => $workspace->bill_approval, 'threshold_minor' => $workspace->bill_approval_threshold_minor];
            $workspace->forceFill([
                'bill_approval' => $enabled,
                'bill_approval_threshold_minor' => $enabled ? $thresholdMinor : null,
            ])->save();
            $this->audit->record('approval_rules.bills_changed', $workspace, $before, ['enabled' => $enabled, 'threshold_minor' => $workspace->bill_approval_threshold_minor]);

            return $workspace;
        });
    }

    /**
     * The bill's total in the books' currency, tax included, as the approval
     * rules see it.
     *
     * @param  list<array{amount_minor: int, tax_code?: TaxCode|null}>  $lines
     * @param  array{currency: string, rate: string}|null  $foreign
     */
    public static function booksTotal(array $lines, int $taxMinor, ?array $foreign): int
    {
        $total = $taxMinor;
        foreach ($lines as $line) {
            $total += $line['amount_minor'] + (($line['tax_code'] ?? null)?->taxOn($line['amount_minor']) ?? 0);
        }

        return $foreign === null ? $total : Currencies::toBooks($total, $foreign['currency'], $foreign['rate']);
    }

    /**
     * Holds a bill for approval.
     *
     * @param  list<array{account: Account, description: string, amount_minor: int, tax_code?: TaxCode|null, cost_centre?: DimensionValue|null, project?: DimensionValue|null, activity?: DimensionValue|null, fund?: DimensionValue|null, grant?: DimensionValue|null}>  $lines
     * @param  array{currency: string, rate: string}|null  $foreign
     *
     * @throws ValidationException
     */
    public function submit(Supplier $supplier, CarbonImmutable $billDate, ?CarbonImmutable $dueOn, ?string $supplierReference, array $lines, int $taxMinor, ?string $memo, User $by, ?array $foreign = null, ?BillDraft $corrects = null): BillDraft
    {
        $this->periods->postingDate($billDate);
        $total = self::booksTotal($lines, $taxMinor, $foreign);

        return DB::transaction(function () use ($supplier, $billDate, $dueOn, $supplierReference, $lines, $taxMinor, $memo, $by, $foreign, $corrects, $total) {
            if ($corrects !== null) {
                $this->correctable($corrects, $by);
            }
            $supplierReference = Payables::normalReference($supplierReference);
            if ($supplierReference !== null) {
                Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();
                if (($duplicate = Payables::duplicateOf($supplier, $supplierReference)) !== null) {
                    throw ValidationException::withMessages(['supplier_reference' => "{$supplier->name}'s invoice {$supplierReference} is already entered as {$duplicate}."]);
                }
            }

            $draft = BillDraft::query()->create([
                'number' => $this->numbers->next('bill_draft', 'BD', 5),
                'status' => BillDraft::PENDING,
                'supplier_id' => $supplier->id,
                'bill_date' => $billDate,
                'due_on' => $dueOn,
                'supplier_reference' => $supplierReference,
                'memo' => $memo,
                'currency' => $foreign['currency'] ?? null,
                'exchange_rate' => $foreign['rate'] ?? null,
                'lines' => array_map(fn (array $line) => [
                    'account_id' => $line['account']->id,
                    'description' => $line['description'],
                    'amount_minor' => $line['amount_minor'],
                    'tax_code_id' => ($line['tax_code'] ?? null)?->id,
                ] + array_combine(
                    array_map(DimensionValue::column(...), DimensionValue::KINDS),
                    array_map(fn (string $kind) => ($line[$kind] ?? null)?->id, DimensionValue::KINDS),
                ), $lines),
                'tax_minor' => $taxMinor,
                'total_minor' => $total,
                'approvals_required' => $this->levels->required(ApprovalLevels::BILL, $total),
                'submitted_by' => $by->id,
                'corrects_id' => $corrects?->id,
            ]);
            $this->audit->record('bill_draft.submitted', $draft, null, ['supplier' => $supplier->name, 'total_minor' => $total, 'bill_date' => $billDate->toDateString()]
                + ($corrects === null ? [] : ['corrects' => $corrects->number]), $by);

            return $draft;
        });
    }

    /**
     * Records the approval. With all the approvals it needs, records the bill
     * (Payables) and returns it; until then the draft keeps waiting and is
     * returned as it is.
     *
     * @throws ValidationException when it is not waiting, is the approver's own or already approved by them, or no longer records (a locked month, a closed account, over budget without a reason)
     */
    public function approve(BillDraft $draft, User $by, ?string $comment = null, ?string $budgetOverride = null, ?ApprovalDelegation $delegation = null): Bill|BillDraft
    {
        return DB::transaction(function () use ($draft, $by, $comment, $budgetOverride, $delegation) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by === $by->id) {
                throw ValidationException::withMessages(['draft' => "{$locked->number} is your own entry: someone else approves it."]);
            }
            $approvers = ApprovalLevels::approverIds($locked);
            if (in_array($by->id, $approvers, true)) {
                throw ValidationException::withMessages(['draft' => "You already approved {$locked->number}: another person gives the next approval."]);
            }
            // In someone's place (Delegations): held to the same rules, checked again under the lock.
            if ($delegation !== null && ($delegation->delegator_id === $locked->submitted_by || in_array($delegation->delegator_id, $approvers, true))) {
                throw ValidationException::withMessages(['draft' => "{$delegation->delegator->name} entered or already approved {$locked->number}: nobody approves it in their place."]);
            }
            $behalf = $delegation === null ? [] : ['on_behalf_of' => $delegation->delegator->name, 'delegation_id' => $delegation->id];

            $given = ApprovalLevels::given($locked) + 1;
            $this->levels->record($locked, ApprovalStep::APPROVED, $by, $comment, $delegation?->delegator_id);
            if ($given < $locked->approvals_required) {
                $this->audit->record('bill_draft.approval_given', $locked, null, ['approvals' => $given, 'of' => $locked->approvals_required] + $behalf, $by);

                return $locked;
            }

            $bill = $this->payables->recordBill(
                $locked->supplier,
                $locked->bill_date,
                $locked->due_on,
                $locked->supplier_reference,
                $this->lines($locked),
                $locked->tax_minor,
                $locked->memo,
                $locked->submitter,
                $locked->currency === null ? null : ['currency' => $locked->currency, 'rate' => (string) $locked->exchange_rate],
                $budgetOverride,
                ['draft' => $locked, 'by' => $by],
            );
            $locked->forceFill(['status' => BillDraft::APPROVED, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'bill_id' => $bill->id])->save();
            $this->audit->record('bill_draft.approved', $locked, ['status' => BillDraft::PENDING], ['status' => BillDraft::APPROVED, 'bill' => $bill->number] + $behalf, $by);

            return $bill;
        });
    }

    /**
     * @throws ValidationException when it is not waiting, or is the reviewer's own (withdraw it instead)
     */
    public function reject(BillDraft $draft, string $reason, User $by): BillDraft
    {
        return $this->close($draft, BillDraft::REJECTED, ApprovalStep::REJECTED, $reason, $by);
    }

    /**
     * Sends it back to whoever entered it, with what to correct. It is closed
     * as it is (never edited); they enter the corrected bill again, which
     * names it (corrects_id) and goes through approval afresh.
     *
     * @throws ValidationException when it is not waiting, or is the reviewer's own
     */
    public function returnForCorrection(BillDraft $draft, string $note, User $by): BillDraft
    {
        return $this->close($draft, BillDraft::RETURNED, ApprovalStep::RETURNED, $note, $by);
    }

    /**
     * Takes back one's own draft while it waits.
     *
     * @throws ValidationException
     */
    public function withdraw(BillDraft $draft, User $by): BillDraft
    {
        return DB::transaction(function () use ($draft, $by) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by !== $by->id) {
                throw ValidationException::withMessages(['draft' => "Only the person who entered {$locked->number} can withdraw it."]);
            }

            $locked->forceFill(['status' => BillDraft::WITHDRAWN, 'reviewed_by' => $by->id, 'reviewed_at' => now()])->save();
            $this->audit->record('bill_draft.withdrawn', $locked, ['status' => BillDraft::PENDING], ['status' => BillDraft::WITHDRAWN], $by);

            return $locked;
        });
    }

    /**
     * Whether $by may enter a correction of $returned: theirs, returned, and
     * not corrected already.
     *
     * @throws ValidationException
     */
    public function correctable(BillDraft $returned, User $by): void
    {
        // Locked inside a transaction, so two submissions cannot both correct it.
        $returned = BillDraft::query()->whereKey($returned->id)->lockForUpdate()->firstOrFail();
        if ($returned->status !== BillDraft::RETURNED || $returned->submitted_by !== $by->id) {
            throw ValidationException::withMessages(['corrects' => "Only the person who entered {$returned->number} corrects it, once it is returned."]);
        }
        if (BillDraft::query()->where('corrects_id', $returned->id)->exists()) {
            throw ValidationException::withMessages(['corrects' => "{$returned->number} has already been corrected."]);
        }
    }

    /**
     * The draft's lines with today's accounts, tax codes and dimension values.
     *
     * @return list<array{account: Account, description: string, amount_minor: int, tax_code: TaxCode|null, cost_centre: DimensionValue|null, project: DimensionValue|null, activity: DimensionValue|null, fund: DimensionValue|null, grant: DimensionValue|null}>
     *
     * @throws ValidationException when an account or tax code no longer exists
     */
    private function lines(BillDraft $draft): array
    {
        $accounts = Account::query()->whereIn('id', array_column($draft->lines, 'account_id'))->get()->keyBy('id');
        $taxCodes = TaxCode::query()->whereIn('id', array_filter(array_column($draft->lines, 'tax_code_id')))->get()->keyBy('id');
        $values = DimensionValue::query()->whereIn('id', StoredLines::dimensionIds($draft->lines))->get()->keyBy('id');

        $lines = [];
        foreach ($draft->lines as $index => $line) {
            $value = fn (string $kind): ?DimensionValue => isset($line[DimensionValue::column($kind)]) ? $values->get($line[DimensionValue::column($kind)]) : null;
            $lines[] = [
                'account' => $accounts->get($line['account_id']) ?? throw ValidationException::withMessages(["lines.{$index}.account_id" => 'An account on this bill no longer exists.']),
                'description' => $line['description'],
                'amount_minor' => (int) $line['amount_minor'],
                'tax_code' => $line['tax_code_id'] === null ? null : ($taxCodes->get($line['tax_code_id']) ?? throw ValidationException::withMessages(["lines.{$index}.tax_code_id" => 'A tax code on this bill no longer exists.'])),
                'cost_centre' => $value(DimensionValue::COST_CENTRE),
                'project' => $value(DimensionValue::PROJECT),
                'activity' => $value(DimensionValue::ACTIVITY),
                'fund' => $value(DimensionValue::FUND),
                'grant' => $value(DimensionValue::GRANT),
                'department' => $value(DimensionValue::DEPARTMENT),
                'location' => $value(DimensionValue::LOCATION),
                'output' => $value(DimensionValue::OUTPUT),
            ];
        }

        return $lines;
    }

    private function close(BillDraft $draft, string $status, string $decision, string $note, User $by): BillDraft
    {
        return DB::transaction(function () use ($draft, $status, $decision, $note, $by) {
            $locked = $this->pending($draft);
            if ($locked->submitted_by === $by->id) {
                throw ValidationException::withMessages(['draft' => "{$locked->number} is your own entry: withdraw it instead."]);
            }

            $this->levels->record($locked, $decision, $by, $note);
            $locked->forceFill(['status' => $status, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note])->save();
            $this->audit->record("bill_draft.{$status}", $locked, ['status' => BillDraft::PENDING], ['status' => $status, 'note' => $note], $by);

            return $locked;
        });
    }

    private function pending(BillDraft $draft): BillDraft
    {
        $locked = BillDraft::query()->with(['supplier', 'submitter'])->whereKey($draft->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== BillDraft::PENDING) {
            throw ValidationException::withMessages(['draft' => "{$locked->number} is no longer waiting for approval."]);
        }

        return $locked;
    }
}
