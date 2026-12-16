<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\BillDraft;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\JournalLine;
use App\Models\PaymentRequest;
use App\Models\PurchaseOrderCommitment;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keeps spending within the budget when the organization switches budget
 * control on (Approval rules).
 *
 * For each expense account on a bill, petty cash voucher or expense payment
 * request, the budget is the year's total for that account in the budget of
 * the line's cost centre, or else the organization-wide budget (the latest
 * saved one when a year has several). Only approved budgets count
 * (BudgetApprovals): a draft or one waiting for approval controls nothing. What is used is everything posted to
 * the account that year (for that cost centre, under a cost-centre budget)
 * plus expense payment requests on it still waiting to be paid and bills
 * on it held for approval (commitments). The
 * organization-wide budget covers what no cost-centre budget does: spending
 * of cost centres with a budget of their own is not counted against it. A year or
 * cost centre with no budget at all is not controlled; an account left out
 * of an existing budget has a budget of zero.
 *
 * Budgets of a project, activity, fund or grant are checked as well, each
 * on its own: spending tagged with the value (or a value under it) against
 * that budget's total for the account. Forecasts, and budgets replaced by an
 * approved revision, control nothing (Budget::controlling()).
 *
 * Going over is refused unless overridden with a reason by someone who sets
 * budgets (finance.budgets.manage); every override is in the audit trail.
 */
class BudgetControl
{
    public const OVERRIDE_PERMISSION = 'finance.budgets.manage';

    public function __construct(private readonly Audit $audit) {}

    public function enabled(): bool
    {
        return Workspace::current()->budget_control ?? false;
    }

    /**
     * Turns budget control on or off (finance.approvals.configure), audited.
     */
    public function configure(bool $on): Workspace
    {
        $workspace = Workspace::current() ?? throw ValidationException::withMessages(['budget_control' => 'This organization is not set up yet.']);

        return DB::transaction(function () use ($workspace, $on) {
            $before = ['budget_control' => $workspace->budget_control];
            $workspace->forceFill(['budget_control' => $on])->save();
            $this->audit->record('approval_rules.budget_changed', $workspace, $before, ['budget_control' => $on]);

            return $workspace;
        });
    }

    /**
     * The accounts the spending would take over budget, with the figures; an
     * empty list when it fits, or control is off.
     *
     * @param  list<array{account: Account, cost_centre_id?: string|null, dimensions?: array<string, string>, amount_minor: int}>  $lines  amounts in the books' currency; dimensions: kind => value id
     * @return list<array{account: string, costCentreId: string|null, budgetMinor: int, usedMinor: int, addingMinor: int, overMinor: int}>
     */
    public function overruns(array $lines, CarbonImmutable $on, ?string $exceptRequestId = null, ?string $exceptDraftId = null): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $year = FiscalYear::query()->whereDate('starts_on', '<=', $on)->whereDate('ends_on', '>=', $on)->first();
        if ($year === null) {
            return [];
        }

        // Several lines on one account and cost centre are one amount.
        $groups = [];
        foreach ($lines as $line) {
            if ($line['account']->type !== AccountType::Expense || $line['amount_minor'] <= 0) {
                continue;
            }
            $key = $line['account']->id.'|'.($line['cost_centre_id'] ?? '');
            $groups[$key] ??= ['account' => $line['account'], 'cost_centre_id' => $line['cost_centre_id'] ?? null, 'amount_minor' => 0];
            $groups[$key]['amount_minor'] += $line['amount_minor'];
        }

        $overruns = [];
        foreach ($groups as $group) {
            $budget = $this->budgetFor($year, $group['cost_centre_id']);
            if ($budget === null) {
                continue;
            }
            $centre = $budget->cost_centre_id;
            // Under the organization-wide budget, leave out cost centres that have their own.
            $excluded = $centre === null ? $this->budgetedCentres($year) : [];
            $planned = (int) BudgetLine::query()->where('budget_id', $budget->id)->where('account_id', $group['account']->id)->sum('amount_minor');
            $used = $this->posted($group['account'], $year, $centre, $excluded) + $this->waiting($group['account'], $year, $centre, $excluded, $exceptRequestId)
                + ($this->held($year->starts_on, $year->ends_on, fn (array $line) => $centre !== null
                    ? ($line['cost_centre_id'] ?? null) === $centre
                    : ! in_array($line['cost_centre_id'] ?? null, $excluded, true), $exceptDraftId)[$group['account']->id] ?? 0)
                + ($centre === null ? ($this->ordered($year->starts_on, $year->ends_on)[$group['account']->id] ?? 0) : 0);
            $over = $used + $group['amount_minor'] - $planned;
            if ($over > 0) {
                $overruns[] = [
                    'account' => $group['account']->label(),
                    'costCentreId' => $centre,
                    'budgetMinor' => $planned,
                    'usedMinor' => $used,
                    'addingMinor' => $group['amount_minor'],
                    'overMinor' => $over,
                ];
            }
        }

        return [...$overruns, ...$this->dimensionOverruns($lines, $year, $exceptRequestId, $exceptDraftId)];
    }

    /**
     * Overruns of project, activity, fund and grant budgets: each budget of
     * the line's value or a value above it.
     *
     * @param  list<array{account: Account, cost_centre_id?: string|null, dimensions?: array<string, string>, amount_minor: int}>  $lines
     * @return list<array{account: string, costCentreId: string|null, budgetMinor: int, usedMinor: int, addingMinor: int, overMinor: int}>
     */
    private function dimensionOverruns(array $lines, FiscalYear $year, ?string $exceptRequestId, ?string $exceptDraftId): array
    {
        $groups = [];
        foreach ($lines as $line) {
            if ($line['account']->type !== AccountType::Expense || $line['amount_minor'] <= 0) {
                continue;
            }
            foreach ($line['dimensions'] ?? [] as $kind => $valueId) {
                if ($kind === DimensionValue::COST_CENTRE || $valueId === '') {
                    continue;
                }
                foreach ($this->budgetsAbove($year, $valueId) as $budget) {
                    $key = $budget->id.'|'.$line['account']->id;
                    $groups[$key] ??= ['budget' => $budget, 'account' => $line['account'], 'amount_minor' => 0];
                    $groups[$key]['amount_minor'] += $line['amount_minor'];
                }
            }
        }

        $overruns = [];
        foreach ($groups as $group) {
            /** @var Budget $budget */
            $budget = $group['budget'];
            $value = $budget->dimension ?? throw new \LogicException('A dimension budget without its value.');
            $ids = DimensionValue::withDescendants($value->id);
            $planned = (int) BudgetLine::query()->where('budget_id', $budget->id)->where('account_id', $group['account']->id)->sum('amount_minor');
            $used = $this->postedTagged($group['account'], $year, $value->kind, $ids)
                + ($value->kind === DimensionValue::PROJECT ? $this->waitingForProjects($group['account'], $year, $ids, $exceptRequestId) : 0)
                + ($this->held($year->starts_on, $year->ends_on, fn (array $line) => in_array($line[DimensionValue::column($value->kind)] ?? null, $ids, true), $exceptDraftId)[$group['account']->id] ?? 0);
            $over = $used + $group['amount_minor'] - $planned;
            if ($over > 0) {
                $overruns[] = [
                    'account' => $group['account']->label().' ('.$value->label().')',
                    'costCentreId' => null,
                    'budgetMinor' => $planned,
                    'usedMinor' => $used,
                    'addingMinor' => $group['amount_minor'],
                    'overMinor' => $over,
                ];
            }
        }

        return $overruns;
    }

    /**
     * What is committed and not yet in the books for the budget's scope,
     * by account, in the books' currency: expense payment requests waiting
     * to be paid (dated in the range; they carry a cost centre and project
     * only) and bills held for approval (dated in the range).
     *
     * @return array<string, int> account id => amount
     */
    public function committed(Budget $budget, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $value = $budget->budgetedFor();
        $ids = $value === null ? null : DimensionValue::withDescendants($value->id);
        $column = $value === null ? null : DimensionValue::column($value->kind);
        $totals = $this->held($from, $to, fn (array $line) => $ids === null || in_array($line[(string) $column] ?? null, $ids, true));
        if ($value === null) {
            foreach ($this->ordered($from, $to) as $accountId => $amount) {
                $totals[$accountId] = ($totals[$accountId] ?? 0) + $amount;
            }
        }
        if ($value !== null && ! in_array($value->kind, [DimensionValue::COST_CENTRE, DimensionValue::PROJECT], true)) {
            return $totals;
        }

        $requests = PaymentRequest::query()
            ->where('kind', PaymentRequest::EXPENSE)
            ->whereIn('status', PaymentRequest::OPEN)
            ->whereNotNull('other_account_id')
            ->whereDate('pay_on', '>=', $from)->whereDate('pay_on', '<=', $to)
            ->when($ids !== null, fn ($query) => $query->whereIn((string) $column, (array) $ids))
            ->groupBy('other_account_id')
            ->selectRaw('other_account_id, SUM(books_minor) AS total')
            ->toBase()->get();
        foreach ($requests as $row) {
            $totals[(string) $row->other_account_id] = ($totals[(string) $row->other_account_id] ?? 0) + (int) $row->total;
        }

        return $totals;
    }

    /**
     * Purchase orders from Procurement still to be billed, issued in the
     * range, by expense account. They carry no cost centre or project, so
     * only organization-wide budgets count them.
     *
     * @return array<string, int> account id => amount
     */
    private function ordered(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return PurchaseOrderCommitment::query()->where('status', PurchaseOrderCommitment::OPEN)->whereNotNull('account_id')
            ->whereColumn('billed_minor', '<', 'total_minor')
            ->whereDate('issued_on', '>=', $from)->whereDate('issued_on', '<=', $to)
            ->groupBy('account_id')->selectRaw('account_id, SUM(total_minor - billed_minor) AS remaining')
            ->toBase()->pluck('remaining', 'account_id')->map(fn ($amount) => (int) $amount)->all();
    }

    /**
     * Bills held for approval (App\Finance\BillApprovals) dated in the range,
     * by account, in the books' currency at the bill's rate. Tax is left out.
     *
     * @param  callable(array<string, mixed>): bool  $matches  on a draft's line
     * @return array<string, int> account id => amount
     */
    private function held(CarbonImmutable $from, CarbonImmutable $to, callable $matches, ?string $exceptDraftId = null): array
    {
        $totals = [];
        $drafts = BillDraft::query()->where('status', BillDraft::PENDING)
            ->whereDate('bill_date', '>=', $from)->whereDate('bill_date', '<=', $to)
            ->when($exceptDraftId !== null, fn ($query) => $query->whereKeyNot($exceptDraftId))
            ->get();
        foreach ($drafts as $draft) {
            foreach ($draft->lines as $line) {
                if ($matches($line)) {
                    $amount = $draft->currency === null ? $line['amount_minor'] : Currencies::toBooks($line['amount_minor'], $draft->currency, (string) $draft->exchange_rate);
                    $totals[$line['account_id']] = ($totals[$line['account_id']] ?? 0) + $amount;
                }
            }
        }

        return $totals;
    }

    /**
     * The controlling budgets of a value and of every value above it, locked.
     *
     * @return list<Budget>
     */
    private function budgetsAbove(FiscalYear $year, string $valueId): array
    {
        $chain = [];
        $value = DimensionValue::query()->find($valueId);
        // Parents are checked against cycles when set; the depth cap is a guard only.
        for ($depth = 0; $value !== null && $depth < 20; $depth++) {
            $chain[] = $value->id;
            $value = $value->parent_id === null ? null : DimensionValue::query()->find($value->parent_id);
        }

        return array_values(Budget::query()->with('dimension')->controlling()
            ->where('fiscal_year_id', $year->id)->whereIn('dimension_value_id', $chain)
            ->orderByDesc('updated_at')->lockForUpdate()->get()
            // One budget per value: the latest when there are several.
            ->unique('dimension_value_id')->all());
    }

    /**
     * @param  list<string>  $ids  the value and those under it
     */
    private function postedTagged(Account $account, FiscalYear $year, string $kind, array $ids): int
    {
        $row = JournalLine::query()
            ->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->where('journal_lines.account_id', $account->id)
            ->whereBetween('journals.entry_date', [$year->starts_on->toDateString(), $year->ends_on->toDateString()])
            ->whereIn('journal_lines.'.DimensionValue::column($kind), $ids)
            ->selectRaw('COALESCE(SUM(journal_lines.debit_minor), 0) - COALESCE(SUM(journal_lines.credit_minor), 0) AS net')
            ->toBase()
            ->first();

        return (int) ($row->net ?? 0);
    }

    /**
     * Expense payment requests for these projects still waiting to be paid.
     *
     * @param  list<string>  $ids
     */
    private function waitingForProjects(Account $account, FiscalYear $year, array $ids, ?string $exceptRequestId): int
    {
        return (int) PaymentRequest::query()
            ->where('kind', PaymentRequest::EXPENSE)
            ->whereIn('status', PaymentRequest::OPEN)
            ->where('other_account_id', $account->id)
            ->whereBetween('pay_on', [$year->starts_on->toDateString(), $year->ends_on->toDateString()])
            ->whereIn('project_id', $ids)
            ->when($exceptRequestId !== null, fn ($query) => $query->whereKeyNot($exceptRequestId))
            ->sum('books_minor');
    }

    /**
     * Refuses spending that goes over budget, unless $override (a reason) is
     * given by someone who sets budgets; records the override against
     * $subject once it exists (call recordOverride()).
     *
     * @param  list<array{account: Account, cost_centre_id?: string|null, dimensions?: array<string, string>, amount_minor: int}>  $lines
     * @return list<array{account: string, costCentreId: string|null, budgetMinor: int, usedMinor: int, addingMinor: int, overMinor: int}> the overruns allowed
     *
     * @throws ValidationException
     */
    public function enforce(array $lines, CarbonImmutable $on, ?string $override, User $by, string $field = 'budget_override', ?string $exceptRequestId = null, ?string $exceptDraftId = null): array
    {
        $overruns = $this->overruns($lines, $on, $exceptRequestId, $exceptDraftId);
        if ($overruns === []) {
            return [];
        }
        if (! $by->can(self::OVERRIDE_PERMISSION)) {
            throw ValidationException::withMessages([$field => self::describe($overruns).' Ask someone who sets budgets to allow it.']);
        }
        if (trim((string) $override) === '') {
            throw ValidationException::withMessages([$field => self::describe($overruns).' Give a reason to allow it.']);
        }

        return $overruns;
    }

    /**
     * @param  list<array{account: string, costCentreId: string|null, budgetMinor: int, usedMinor: int, addingMinor: int, overMinor: int}>  $overruns
     */
    public function recordOverride(Model $subject, array $overruns, string $reason, User $by): void
    {
        $this->audit->record('budget.overridden', $subject, null, ['reason' => mb_substr(trim($reason), 0, 500), 'overruns' => $overruns], $by);
    }

    /**
     * "Over budget: Rent by 120.00." for a refusal message.
     *
     * @param  list<array{account: string, overMinor: int}>  $overruns
     */
    public static function describe(array $overruns): string
    {
        return 'Over budget: '.implode('; ', array_map(fn (array $row) => "{$row['account']} by ".Money::toMajor($row['overMinor']), $overruns)).'.';
    }

    private function budgetFor(FiscalYear $year, ?string $costCentreId): ?Budget
    {
        $latest = fn (?string $centre) => Budget::query()
            ->controlling()
            ->where('fiscal_year_id', $year->id)
            ->whereNull('dimension_value_id')
            ->when($centre === null, fn ($query) => $query->whereNull('cost_centre_id'), fn ($query) => $query->where('cost_centre_id', $centre))
            ->orderByDesc('updated_at')
            // Two bills against one budget at once are checked one after the other.
            ->lockForUpdate()
            ->first();

        return ($costCentreId === null ? null : $latest($costCentreId)) ?? $latest(null);
    }

    /**
     * Cost centres with a budget of their own in the year.
     *
     * @return list<string>
     */
    private function budgetedCentres(FiscalYear $year): array
    {
        $centres = [];
        foreach (Budget::query()->controlling()->where('fiscal_year_id', $year->id)->whereNotNull('cost_centre_id')->distinct()->pluck('cost_centre_id') as $id) {
            $centres[] = (string) $id;
        }

        return $centres;
    }

    /**
     * @param  list<string>  $excluded  cost centres left out
     */
    private function posted(Account $account, FiscalYear $year, ?string $costCentreId, array $excluded): int
    {
        $row = JournalLine::query()
            ->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->where('journal_lines.account_id', $account->id)
            ->whereBetween('journals.entry_date', [$year->starts_on->toDateString(), $year->ends_on->toDateString()])
            ->when($costCentreId !== null, fn ($query) => $query->where('journal_lines.cost_centre_id', $costCentreId))
            ->when($excluded !== [], fn ($query) => $query->where(fn ($q) => $q->whereNull('journal_lines.cost_centre_id')->orWhereNotIn('journal_lines.cost_centre_id', $excluded)))
            ->selectRaw('COALESCE(SUM(journal_lines.debit_minor), 0) - COALESCE(SUM(journal_lines.credit_minor), 0) AS net')
            ->toBase()
            ->first();

        return (int) ($row->net ?? 0);
    }

    /**
     * @param  list<string>  $excluded  cost centres left out
     */
    private function waiting(Account $account, FiscalYear $year, ?string $costCentreId, array $excluded, ?string $exceptRequestId): int
    {
        return (int) PaymentRequest::query()
            ->where('kind', PaymentRequest::EXPENSE)
            ->whereIn('status', PaymentRequest::OPEN)
            ->where('other_account_id', $account->id)
            ->whereBetween('pay_on', [$year->starts_on->toDateString(), $year->ends_on->toDateString()])
            ->when($costCentreId !== null, fn ($query) => $query->where('cost_centre_id', $costCentreId))
            ->when($excluded !== [], fn ($query) => $query->where(fn ($q) => $q->whereNull('cost_centre_id')->orWhereNotIn('cost_centre_id', $excluded)))
            ->when($exceptRequestId !== null, fn ($query) => $query->whereKeyNot($exceptRequestId))
            ->sum('books_minor');
    }
}
