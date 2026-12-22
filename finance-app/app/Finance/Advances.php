<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Mail\AdvanceReminder;
use App\Models\Account;
use App\Models\AdvanceSettlement;
use App\Models\DimensionValue;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\PaymentRequest;
use App\Models\PayrollRun;
use App\Models\RunAdjustment;
use App\Models\StaffAdvance;
use App\Models\StaffMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Staff advances, the usual way:
 *
 * - An advance is an "Employee advance" payment request naming a member of
 *   staff and the date it must be accounted for by. A member of staff with
 *   an overdue advance gets no new one. Paying it out (Dr Employee advances,
 *   Cr bank) opens a register entry.
 * - It is settled by an accounting: the expenses (with their dimensions)
 *   plus any cash handed back, or by a write-off of what cannot be
 *   recovered. Either waits for someone else's approval; approving posts it
 *   (Dr expenses / bank / Staff advances written off, Cr Employee advances),
 *   with budget control on the expenses. Nothing settles more than is
 *   outstanding: spending beyond the advance is reimbursed by an expense
 *   request.
 * - Ageing counts days past the accounting date. The register is compared
 *   with the Employee advances balance; advances recorded by Projects
 *   events, or paid before the register existed, show as the difference.
 *
 * Amounts are in the books' currency (an advance paid from a foreign bank
 * is registered at what it cost the books).
 */
class Advances
{
    public const BUCKETS = ['not_due' => 'Not due', 'd1_30' => '1-30 days', 'd31_60' => '31-60 days', 'd61_90' => '61-90 days', 'd90_plus' => 'Over 90 days'];

    public function __construct(
        private readonly Ledger $ledger,
        private readonly ChartOfAccounts $chart,
        private readonly DocumentNumbers $numbers,
        private readonly BudgetControl $budgets,
        private readonly Audit $audit,
    ) {}

    /** Days between reminders about the same advance. */
    public const REMIND_EVERY_DAYS = 7;

    /**
     * Mails each member of staff with an overdue, unsettled advance, at most once
     * every REMIND_EVERY_DAYS per advance. Staff without an email are skipped (they
     * stay on the ageing report). Returns the number of reminders sent.
     */
    public function remindOverdue(CarbonImmutable $today, string $organization): int
    {
        $sent = 0;
        $advances = StaffAdvance::query()->with('staffMember')->where('status', StaffAdvance::OPEN)->whereDate('due_on', '<', $today)
            ->where(fn ($query) => $query->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $today->subDays(self::REMIND_EVERY_DAYS)->endOfDay()))
            ->orderBy('due_on')->get();

        foreach ($advances as $advance) {
            $email = $advance->staffMember->email;
            if ($email === null || $email === '' || ! $advance->staffMember->active) {
                continue;
            }

            Mail::to($email)->send(new AdvanceReminder($advance->staffMember->name, $advance->number, $this->money($advance->amount_minor - $advance->settled_minor), $advance->due_on->format('j M Y'), $organization));
            DB::transaction(function () use ($advance, $today) {
                $advance->forceFill(['last_reminded_at' => $today->setTimeFromTimeString(now()->format('H:i:s'))])->save();
                $this->audit->record('staff_advance.reminded', $advance, null, ['to' => $advance->staffMember->name]);
            });
            $sent++;
        }

        return $sent;
    }

    /**
     * @param  array{name: string, staff_number?: string|null, email?: string|null, phone?: string|null, payroll_reference?: string|null, active?: bool}  $data
     */
    public function saveStaff(?StaffMember $staff, array $data, User $by): StaffMember
    {
        return DB::transaction(function () use ($staff, $data, $by) {
            $before = $staff?->only(array_keys($data));
            $staff ??= new StaffMember;
            $staff->fill($data)->save();
            $this->audit->record($before === null ? 'staff_member.created' : 'staff_member.updated', $staff, $before, $staff->only(array_keys($data)), $by);

            return $staff;
        });
    }

    /**
     * Refuses a new advance for someone inactive, or who has not accounted
     * for an advance that is due.
     *
     * @throws ValidationException
     */
    public function checkNewAdvance(StaffMember $staff, CarbonImmutable $today): void
    {
        if (! $staff->active) {
            throw ValidationException::withMessages(['staff_member_id' => "{$staff->name} is no longer active."]);
        }
        $overdue = StaffAdvance::query()->where('staff_member_id', $staff->id)->where('status', StaffAdvance::OPEN)->whereDate('due_on', '<', $today)->orderBy('due_on')->first();
        if ($overdue !== null) {
            throw ValidationException::withMessages(['staff_member_id' => "{$staff->name} has not accounted for {$overdue->number}, due {$overdue->due_on->format('j M Y')}: settle it first."]);
        }
    }

    /**
     * Opens the register entry for a disbursed advance request; called in
     * the disbursement's transaction. Requests without a member of staff
     * (raised before the register) open nothing.
     */
    public function open(PaymentRequest $request, Journal $journal, CarbonImmutable $paidOn): ?StaffAdvance
    {
        if ($request->kind !== PaymentRequest::ADVANCE || $request->staff_member_id === null) {
            return null;
        }
        $amount = (int) JournalLine::query()->where('journal_id', $journal->id)->where('account_id', $this->chart->advances()->id)->sum('debit_minor');
        $dueOn = isset($request->details['liquidate_by']) ? CarbonImmutable::parse($request->details['liquidate_by']) : $paidOn->addDays(30);

        $advance = StaffAdvance::query()->create([
            'number' => $this->numbers->next('staff_advance', 'ADV'),
            'staff_member_id' => $request->staff_member_id,
            'payment_request_id' => $request->id,
            'purpose' => mb_substr($request->description, 0, 255),
            'cost_centre_id' => $request->cost_centre_id,
            'project_id' => $request->project_id,
            'amount_minor' => $amount,
            'paid_on' => $paidOn,
            'due_on' => $dueOn->lessThan($paidOn) ? $paidOn : $dueOn,
            'status' => StaffAdvance::OPEN,
        ]);
        $this->audit->record('staff_advance.opened', $advance, null, ['number' => $advance->number, 'amount_minor' => $amount, 'due_on' => $advance->due_on->toDateString(), 'payment_request' => $request->number]);

        return $advance;
    }

    /**
     * An accounting for an advance: expense lines (StoredLines, the amount
     * as debit_minor) and cash handed back into $refundAccount.
     *
     * @param  list<array{account_id: string, debit_minor: int, credit_minor: int, description: string|null, cost_centre_id: string|null, project_id: string|null, activity_id: string|null, fund_id: string|null, grant_id: string|null}>  $lines
     *
     * @throws ValidationException
     */
    public function account(StaffAdvance $advance, CarbonImmutable $on, array $lines, int $refundMinor, ?Account $refundAccount, ?string $note, User $by): AdvanceSettlement
    {
        $expenses = array_sum(array_column($lines, 'debit_minor'));
        if ($expenses + $refundMinor <= 0) {
            throw ValidationException::withMessages(['lines' => 'List what was spent, or the cash handed back.']);
        }
        if ($refundMinor > 0 && ($refundAccount === null || ! $refundAccount->isBank() || $refundAccount->currency !== null)) {
            // shortcut: cash returns only into accounts in the books' currency; add a rate if foreign cash comes back.
            throw ValidationException::withMessages(['refund_account_id' => 'Choose the bank or cash account, in the books\' currency, the money went back into.']);
        }

        return $this->submit($advance, AdvanceSettlement::EXPENSES, $on, $lines, $expenses, $refundMinor, $refundMinor > 0 ? $refundAccount : null, $note, $by);
    }

    /**
     * What cannot be recovered, to Staff advances written off, with the reason.
     *
     * @throws ValidationException
     */
    public function writeOff(StaffAdvance $advance, CarbonImmutable $on, int $amountMinor, string $reason, User $by): AdvanceSettlement
    {
        if ($amountMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['note' => 'Say why it cannot be recovered.']);
        }

        return $this->submit($advance, AdvanceSettlement::WRITE_OFF, $on, null, 0, 0, null, $reason, $by, $amountMinor);
    }

    /**
     * Posts a settlement someone else submitted.
     *
     * @throws ValidationException
     */
    public function approve(AdvanceSettlement $settlement, User $by, ?string $budgetOverride = null): AdvanceSettlement
    {
        return DB::transaction(function () use ($settlement, $by, $budgetOverride) {
            $locked = $this->pending($settlement, $by);
            $advance = StaffAdvance::query()->whereKey($locked->staff_advance_id)->lockForUpdate()->firstOrFail();
            if ($locked->total_minor > $advance->outstandingMinor()) {
                throw ValidationException::withMessages(['settlement' => "Only {$this->money($advance->outstandingMinor())} of {$advance->number} is outstanding: reject this and submit it again."]);
            }

            $staff = $advance->staffMember()->firstOrFail();
            $debits = $locked->kind === AdvanceSettlement::WRITE_OFF
                ? [['account' => $this->chart->onDemand(Account::ADVANCES_WRITTEN_OFF), 'debit' => $locked->total_minor, 'description' => $locked->note]]
                : StoredLines::toLedger($locked->lines ?? []);
            $overruns = $this->budgets->enforce(array_map(fn (array $line) => [
                'account' => $line['account'],
                'cost_centre_id' => ($line['cost_centre'] ?? null)?->id,
                'dimensions' => array_map(fn (DimensionValue $value) => $value->id, array_filter(array_intersect_key($line, array_flip(DimensionValue::KINDS)))),
                'amount_minor' => $line['debit'],
            ], array_values(array_filter($debits, fn (array $line) => $line['account']->type === AccountType::Expense))), $locked->settled_on, $budgetOverride, $by);
            if ($locked->refund_minor > 0) {
                $debits[] = ['account' => Account::query()->findOrFail($locked->refund_account_id), 'debit' => $locked->refund_minor, 'description' => 'Cash returned'];
            }

            $label = $locked->kind === AdvanceSettlement::WRITE_OFF ? 'written off' : 'accounted for';
            $journal = $this->ledger->post($locked->settled_on, mb_substr("Advance {$advance->number} {$label} by {$staff->name}", 0, 255), [
                ...$debits,
                ['account' => $this->chart->advances(), 'credit' => $locked->total_minor, 'description' => $staff->name],
            ], ['source_type' => Journal::ADVANCE_SETTLEMENT, 'source_reference' => $advance->number, 'require_dimensions' => true], $by);
            $journal->forceFill(['approved_by' => $by->id, 'approved_at' => now()])->save();

            $locked->forceFill([
                'status' => AdvanceSettlement::APPROVED,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'journal_id' => $journal->id,
                'budget_override' => $overruns === [] ? null : $budgetOverride,
            ])->save();
            $before = ['settled_minor' => $advance->settled_minor, 'status' => $advance->status];
            $advance->settled_minor += $locked->total_minor;
            if ($advance->outstandingMinor() === 0) {
                $advance->status = StaffAdvance::SETTLED;
                $advance->settled_at = now()->toImmutable();
            }
            $advance->save();

            if ($overruns !== []) {
                $this->budgets->recordOverride($locked, $overruns, (string) $budgetOverride, $by);
            }
            $this->audit->record("advance_settlement.{$locked->kind}_approved", $locked, ['status' => AdvanceSettlement::PENDING], ['status' => $locked->status, 'journal_id' => $journal->id, 'total_minor' => $locked->total_minor], $by);
            $this->audit->record('staff_advance.settled_changed', $advance, $before, ['settled_minor' => $advance->settled_minor, 'status' => $advance->status], $by);

            return $locked;
        });
    }

    /**
     * @throws ValidationException
     */
    public function reject(AdvanceSettlement $settlement, string $note, User $by): AdvanceSettlement
    {
        return DB::transaction(function () use ($settlement, $note, $by) {
            $locked = $this->pending($settlement, $by);
            $locked->forceFill(['status' => AdvanceSettlement::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record("advance_settlement.{$locked->kind}_rejected", $locked, ['status' => AdvanceSettlement::PENDING], ['status' => $locked->status, 'note' => $note], $by);

            return $locked;
        });
    }

    /**
     * Open advances by how long they are past their accounting date, with
     * the register compared with the Employee advances balance.
     *
     * @return array{rows: list<array{id: string, number: string, staff: string, purpose: string, costCentre: string, project: string, paidOn: string, dueOn: string, daysOverdue: int, bucket: string, amountMinor: int, outstandingMinor: int}>, buckets: array<string, int>, byCostCentre: array<string, int>, byProject: array<string, int>, registerMinor: int, ledgerMinor: int}
     */
    public function ageing(CarbonImmutable $today): array
    {
        $buckets = array_fill_keys(array_keys(self::BUCKETS), 0);
        $rows = [];
        $byCostCentre = $byProject = [];
        $dimensions = DimensionValue::query()->whereIn('kind', [DimensionValue::COST_CENTRE, DimensionValue::PROJECT])->get()->keyBy('id');
        foreach (StaffAdvance::query()->with('staffMember')->where('status', StaffAdvance::OPEN)->orderBy('due_on')->get() as $advance) {
            $costCentre = $dimensions->get($advance->cost_centre_id)?->label() ?? 'None';
            $project = $dimensions->get($advance->project_id)?->label() ?? 'None';
            $byCostCentre[$costCentre] = ($byCostCentre[$costCentre] ?? 0) + $advance->outstandingMinor();
            $byProject[$project] = ($byProject[$project] ?? 0) + $advance->outstandingMinor();
            $days = max(0, (int) $advance->due_on->diffInDays($today, false));
            $bucket = match (true) {
                $days === 0 => 'not_due',
                $days <= 30 => 'd1_30',
                $days <= 60 => 'd31_60',
                $days <= 90 => 'd61_90',
                default => 'd90_plus',
            };
            $buckets[$bucket] += $advance->outstandingMinor();
            $rows[] = [
                'id' => $advance->id,
                'number' => $advance->number,
                'staff' => $advance->staffMember->name,
                'purpose' => $advance->purpose,
                'costCentre' => $costCentre,
                'project' => $project,
                'paidOn' => $advance->paid_on->toDateString(),
                'dueOn' => $advance->due_on->toDateString(),
                'daysOverdue' => $days,
                'bucket' => $bucket,
                'amountMinor' => $advance->amount_minor,
                'outstandingMinor' => $advance->outstandingMinor(),
            ];
        }
        $account = $this->chart->advances();
        $ledger = JournalLine::query()->where('account_id', $account->id)->selectRaw('coalesce(sum(debit_minor), 0) as debits, coalesce(sum(credit_minor), 0) as credits')->first();

        return [
            'rows' => $rows,
            'buckets' => $buckets,
            'registerMinor' => array_sum($buckets),
            'byCostCentre' => $byCostCentre,
            'byProject' => $byProject,
            'ledgerMinor' => (int) ($ledger?->getAttribute('debits') ?? 0) - (int) ($ledger?->getAttribute('credits') ?? 0),
        ];
    }

    /**
     * @param  list<array<string, mixed>>|null  $lines
     *
     * @throws ValidationException
     */
    private function submit(StaffAdvance $advance, string $kind, CarbonImmutable $on, ?array $lines, int $expensesMinor, int $refundMinor, ?Account $refundAccount, ?string $note, User $by, ?int $totalMinor = null): AdvanceSettlement
    {
        $total = $totalMinor ?? $expensesMinor + $refundMinor;

        return DB::transaction(function () use ($advance, $kind, $on, $lines, $expensesMinor, $refundMinor, $refundAccount, $note, $by, $total) {
            $locked = StaffAdvance::query()->whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== StaffAdvance::OPEN) {
                throw ValidationException::withMessages(['advance' => "{$locked->number} is settled."]);
            }
            if ($on->lessThan($locked->paid_on)) {
                throw ValidationException::withMessages(['settled_on' => 'It cannot be settled before it was paid ('.$locked->paid_on->format('j M Y').').']);
            }
            $waiting = (int) AdvanceSettlement::query()->where('staff_advance_id', $locked->id)->where('status', AdvanceSettlement::PENDING)->sum('total_minor');
            $free = $locked->outstandingMinor() - $waiting;
            if ($total > $free) {
                throw ValidationException::withMessages([$kind === AdvanceSettlement::WRITE_OFF ? 'amount' : 'lines' => "At most {$this->money($free)} of {$locked->number} is left to settle".($waiting > 0 ? ' (other settlements are waiting for approval)' : '').'; spending beyond it is reimbursed by an expense request.']);
            }

            $settlement = AdvanceSettlement::query()->create([
                'staff_advance_id' => $locked->id,
                'kind' => $kind,
                'status' => AdvanceSettlement::PENDING,
                'settled_on' => $on,
                'lines' => $lines,
                'expenses_minor' => $expensesMinor,
                'refund_minor' => $refundMinor,
                'refund_account_id' => $refundAccount?->id,
                'total_minor' => $total,
                'note' => $note,
                'submitted_by' => $by->id,
            ]);
            $this->audit->record("advance_settlement.{$kind}_submitted", $settlement, null, ['advance' => $locked->number, 'total_minor' => $total, 'expenses_minor' => $expensesMinor, 'refund_minor' => $refundMinor], $by);

            return $settlement;
        });
    }

    /**
     * What of an advance can still be set against a new payroll deduction: what is
     * outstanding, less settlements waiting for approval and what other unapproved
     * payroll runs already recover.
     */
    public function recoverableMinor(StaffAdvance $advance, ?string $exceptRunId = null): int
    {
        $waiting = (int) AdvanceSettlement::query()->where('staff_advance_id', $advance->id)->where('status', AdvanceSettlement::PENDING)->sum('total_minor');
        $planned = (int) RunAdjustment::query()
            ->where('staff_advance_id', $advance->id)
            ->when($exceptRunId !== null, fn ($query) => $query->where('payroll_run_id', '!=', $exceptRunId))
            ->whereIn('payroll_run_id', PayrollRun::query()->whereIn('status', [PayrollRun::DRAFT, PayrollRun::REVIEWED])->select('id'))
            ->sum('amount_minor');

        return max(0, $advance->outstandingMinor() - $waiting - $planned);
    }

    /**
     * Sets what an approved payroll run deducted for advances against them, in the
     * approval's transaction: the register moves with the journal that credited
     * Employee advances. Refuses (and so the approval) when an advance has been
     * settled or has too little left since the deduction was added.
     *
     * @throws ValidationException
     */
    public function recoverFromPay(PayrollRun $run, ?Journal $journal, User $by): void
    {
        $adjustments = RunAdjustment::query()->where('payroll_run_id', $run->id)->whereNotNull('staff_advance_id')->orderBy('created_at')->orderBy('id')->get();
        foreach ($adjustments as $adjustment) {
            $advance = StaffAdvance::query()->whereKey($adjustment->staff_advance_id)->lockForUpdate()->firstOrFail();
            $waiting = (int) AdvanceSettlement::query()->where('staff_advance_id', $advance->id)->where('status', AdvanceSettlement::PENDING)->sum('total_minor');
            if ($advance->status !== StaffAdvance::OPEN || $adjustment->amount_minor > $advance->outstandingMinor() - $waiting) {
                throw ValidationException::withMessages(['run' => "{$advance->number} no longer has {$this->money($adjustment->amount_minor)} left to recover: remove that deduction and prepare the payroll again."]);
            }

            $settlement = AdvanceSettlement::query()->create([
                'staff_advance_id' => $advance->id,
                'kind' => AdvanceSettlement::PAYROLL,
                'status' => AdvanceSettlement::APPROVED,
                'settled_on' => $run->period_end,
                'total_minor' => $adjustment->amount_minor,
                'note' => "Recovered from pay: payroll {$run->number}",
                'submitted_by' => $adjustment->created_by,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'journal_id' => $journal?->id,
                'payroll_run_id' => $run->id,
            ]);
            $this->moveSettled($advance, $adjustment->amount_minor, 'payroll.advance_recovered', $settlement, $by);
        }
    }

    /**
     * Takes back what a reversed payroll run recovered: the advance is owed again.
     */
    public function undoRecoveryFromPay(PayrollRun $run, User $by): void
    {
        $settlements = AdvanceSettlement::query()->where('payroll_run_id', $run->id)->where('status', AdvanceSettlement::APPROVED)->lockForUpdate()->get();
        foreach ($settlements as $settlement) {
            $advance = StaffAdvance::query()->whereKey($settlement->staff_advance_id)->lockForUpdate()->firstOrFail();
            $settlement->forceFill(['status' => AdvanceSettlement::REVERSED])->save();
            $this->moveSettled($advance, -$settlement->total_minor, 'payroll.advance_recovery_reversed', $settlement, $by);
        }
    }

    private function moveSettled(StaffAdvance $advance, int $deltaMinor, string $action, AdvanceSettlement $settlement, User $by): void
    {
        $before = ['settled_minor' => $advance->settled_minor, 'status' => $advance->status];
        $advance->settled_minor += $deltaMinor;
        $advance->status = $advance->outstandingMinor() === 0 ? StaffAdvance::SETTLED : StaffAdvance::OPEN;
        $advance->settled_at = $advance->status === StaffAdvance::SETTLED ? now()->toImmutable() : null;
        $advance->save();
        $this->audit->record($action, $advance, $before, ['settled_minor' => $advance->settled_minor, 'status' => $advance->status, 'settlement' => $settlement->id, 'payroll_run_id' => $settlement->payroll_run_id], $by);
    }

    /**
     * @throws ValidationException
     */
    private function pending(AdvanceSettlement $settlement, User $by): AdvanceSettlement
    {
        $locked = AdvanceSettlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== AdvanceSettlement::PENDING) {
            throw ValidationException::withMessages(['settlement' => 'This settlement has already been decided.']);
        }
        if ($locked->submitted_by === $by->id) {
            throw ValidationException::withMessages(['settlement' => 'Someone else decides a settlement you submitted.']);
        }

        return $locked;
    }

    private function money(int $minor): string
    {
        return Money::toMajor($minor);
    }
}
