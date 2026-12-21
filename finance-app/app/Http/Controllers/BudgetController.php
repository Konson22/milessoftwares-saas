<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Finance\Attachments;
use App\Finance\BudgetApprovals;
use App\Finance\BudgetControl;
use App\Finance\Budgets;
use App\Finance\BudgetTransfers;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetTransfer;
use App\Models\DimensionValue;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Budgets per financial year, and budget against actual.
 */
class BudgetController extends Controller
{
    public function index(): Response
    {
        $totals = BudgetLine::query()
            ->join('accounts', 'accounts.id', '=', 'budget_lines.account_id')
            ->groupBy('budget_lines.budget_id', 'accounts.type')
            ->selectRaw('budget_lines.budget_id, accounts.type, SUM(budget_lines.amount_minor) AS total')
            ->toBase()
            ->get();
        $total = fn (string $budget, AccountType $type) => (int) ($totals->first(fn ($row) => $row->budget_id === $budget && $row->type === $type->value)->total ?? 0);

        return Inertia::render('budgets/index', [
            'budgets' => Budget::query()->with(['year', 'costCentre', 'dimension'])
                ->join('fiscal_years', 'fiscal_years.id', '=', 'budgets.fiscal_year_id')
                ->orderByDesc('fiscal_years.starts_on')->orderBy('budgets.name')
                ->select('budgets.*')
                ->get()
                ->map(fn (Budget $budget) => [
                    'id' => $budget->id,
                    'name' => $budget->name,
                    'year' => $budget->year->name,
                    'costCentre' => $budget->budgetedFor()?->label(),
                    'version' => $budget->version,
                    'status' => $budget->status,
                    'revenueMinor' => $total($budget->id, AccountType::Revenue),
                    'expensesMinor' => $total($budget->id, AccountType::Expense),
                    'updatedAt' => $budget->updated_at->toIso8601String(),
                ]),
            'years' => FiscalYear::query()->orderByDesc('starts_on')->get()->map(fn (FiscalYear $year) => ['id' => $year->id, 'label' => $year->name]),
            // For the organization, or one value of any kind in use.
            'scopes' => $this->dimensionOptions(),
        ]);
    }

    /**
     * Budget control on or off (Approval rules, finance.approvals.configure).
     */
    public function control(Request $request, BudgetControl $control): RedirectResponse
    {
        $data = $request->validate(['budget_control' => ['required', 'boolean']]);
        $control->configure((bool) $data['budget_control']);

        return back()->with('success', 'Budget control saved.');
    }

    public function store(Request $request, Budgets $budgets): RedirectResponse
    {
        $data = $request->validate([
            'fiscal_year_id' => ['required', 'uuid', $this->ours('fiscal_years')],
            'name' => ['required', 'string', 'max:100'],
            'cost_centre_id' => ['nullable', 'uuid', $this->ours('dimension_values')->where('kind', DimensionValue::COST_CENTRE)],
            // A cost centre, project, activity, fund or grant in use.
            'scope_id' => ['nullable', 'uuid', 'prohibits:cost_centre_id', $this->ours('dimension_values')->whereIn('kind', DimensionValue::enabledKinds())],
            'copy' => ['nullable', Rule::in(['none', 'actuals'])],
            'uplift' => ['nullable', 'string', 'regex:/^-?\d{1,3}(\.\d{1,2})?$/'],
        ]);

        $budget = $budgets->create(
            FiscalYear::query()->findOrFail((string) $data['fiscal_year_id']),
            trim((string) $data['name']),
            ($id = $data['cost_centre_id'] ?? $data['scope_id'] ?? null) === null ? null : DimensionValue::query()->findOrFail((string) $id),
            ($data['copy'] ?? 'none') === 'actuals',
            ($data['uplift'] ?? '') === '' ? '0' : (string) $data['uplift'],
            $this->user($request),
        );

        return redirect()->route('budgets.show', $budget)->with('success', "Budget {$budget->name} added.");
    }

    /**
     * The budget as a grid: revenue and expense accounts by month.
     */
    public function show(Request $request, Budget $budget, BudgetApprovals $approvals): Response
    {
        $budget->load(['year.periods', 'costCentre', 'dimension', 'revises', 'submitter', 'approver']);
        $amounts = [];
        foreach ($budget->lines as $line) {
            $amounts[$line->account_id][$line->period] = $line->amount_minor;
        }
        $user = $this->user($request);

        return Inertia::render('budgets/show', [
            'attachments' => app(Attachments::class)->listFor($budget),
            'canAttach' => Attachments::canAdd(request()->user(), 'budgets'),
            'budget' => [
                'id' => $budget->id,
                'name' => $budget->name,
                'year' => $budget->year->name,
                'costCentre' => $budget->budgetedFor()?->label(),
                'version' => $budget->version,
                'revises' => $budget->revises === null ? null : ['id' => $budget->revises->id, 'name' => $budget->revises->name],
                // Revisions and forecasts made from it.
                'later' => Budget::query()->where('revises_id', $budget->id)->orderBy('created_at')->get()
                    ->map(fn (Budget $later) => ['id' => $later->id, 'name' => $later->name, 'version' => $later->version, 'status' => $later->status]),
                'status' => $budget->status,
                'submittedBy' => $budget->submitter?->name,
                'submittedAt' => $budget->submitted_at?->toIso8601String(),
                'approvedBy' => $budget->approver?->name,
                'approvedAt' => $budget->approved_at?->toIso8601String(),
                'statusNote' => $budget->status_note,
            ],
            'approval' => [
                'enabled' => $approvals->enabled(),
                'editable' => $budget->status === Budget::DRAFT || ($budget->status === Budget::APPROVED && ! $approvals->enabled()),
                // Someone else's submitted budget, and the right to decide it.
                'canDecide' => $budget->status === Budget::SUBMITTED && $budget->submitted_by !== $user->id && $user->can(BudgetApprovals::PERMISSION),
            ],
            'periods' => $budget->year->periods->map(fn (FiscalPeriod $period) => ['number' => $period->number, 'label' => $period->label()]),
            'accounts' => $this->budgetAccounts(array_keys($amounts))->map(fn (Account $account) => [
                'id' => $account->id,
                'label' => $account->label(),
                'type' => $account->type->value,
            ]),
            'amounts' => (object) $amounts,
            'transfers' => BudgetTransfer::query()->with(['fromAccount', 'toAccount', 'requester', 'decider'])->where(fn ($query) => $query->where('budget_id', $budget->id)->orWhere('to_budget_id', $budget->id))->orderByDesc('created_at')->get()
                ->map(fn (BudgetTransfer $transfer) => [
                    'id' => $transfer->id,
                    'otherBudget' => $transfer->to_budget_id === null ? null : ['direction' => $transfer->budget_id === $budget->id ? 'to' : 'from', 'name' => Budget::query()->find($transfer->budget_id === $budget->id ? $transfer->to_budget_id : $transfer->budget_id)?->name],
                    'from' => $transfer->fromAccount->label(),
                    'fromPeriod' => $transfer->from_period,
                    'to' => $transfer->toAccount->label(),
                    'toPeriod' => $transfer->to_period,
                    'amountMinor' => $transfer->amount_minor,
                    'reason' => $transfer->reason,
                    'status' => $transfer->status,
                    'requestedBy' => $transfer->requester->name,
                    'own' => $transfer->requested_by === $user->id,
                    'decidedBy' => $transfer->decider?->name,
                    'decisionNote' => $transfer->decision_note,
                    'createdAt' => $transfer->created_at->toIso8601String(),
                ]),
            // Budget moves within an approved budget in use (BudgetTransfers).
            'inUse' => Budget::query()->controlling()->whereKey($budget->id)->exists(),
            // Other budgets of the year the money may go to (cost centre to cost centre).
            'otherBudgets' => Budget::query()->controlling()->where('fiscal_year_id', $budget->fiscal_year_id)->whereKeyNot($budget->id)->orderBy('name')->get(['id', 'name'])->map(fn (Budget $other) => ['id' => $other->id, 'name' => $other->name]),
        ]);
    }

    /**
     * Moves budget between expense accounts or months (BudgetTransfers).
     */
    public function transfer(Request $request, Budget $budget, BudgetTransfers $transfers): RedirectResponse
    {
        $data = $request->validate([
            'from_account_id' => ['required', 'uuid', $this->ours('accounts')],
            'from_period' => ['required', 'integer', 'min:1', 'max:24'],
            'to_account_id' => ['required', 'uuid', $this->ours('accounts')],
            'to_period' => ['required', 'integer', 'min:1', 'max:24'],
            'amount' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:500'],
            'to_budget_id' => ['nullable', 'uuid', $this->ours('budgets')],
        ]);
        $transfer = $transfers->request(
            $budget,
            Account::query()->findOrFail((string) $data['from_account_id']),
            (int) $data['from_period'],
            Account::query()->findOrFail((string) $data['to_account_id']),
            (int) $data['to_period'],
            $this->amountIn((string) $data['amount'], null),
            trim((string) $data['reason']),
            $this->user($request),
            ! empty($data['to_budget_id']) ? Budget::query()->findOrFail((string) $data['to_budget_id']) : null,
        );

        return back()->with('success', $transfer->status === BudgetTransfer::APPLIED ? 'Budget moved.' : 'Transfer asked for: someone else approves it.');
    }

    public function approveTransfer(Request $request, BudgetTransfer $transfer, BudgetTransfers $transfers): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $transfers->approve($transfer, $this->user($request), $data['note'] ?? null);

        return back()->with('success', 'Transfer approved: the budget is moved.');
    }

    public function rejectTransfer(Request $request, BudgetTransfer $transfer, BudgetTransfers $transfers): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $transfers->reject($transfer, $data['note'], $this->user($request));

        return back()->with('success', 'Transfer rejected.');
    }

    public function update(Request $request, Budget $budget, Budgets $budgets, BudgetApprovals $approvals): RedirectResponse
    {
        $approvals->assertEditable($budget);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('budgets', 'name')->where('organization_id', $this->organizationId())->where('fiscal_year_id', $budget->fiscal_year_id)->ignore($budget->id)],
            'amounts' => ['nullable', 'array', 'max:500'],
            'amounts.*' => ['array', 'max:24'],
            'amounts.*.*' => ['nullable', 'string', 'regex:/^-?\d{1,12}(\.\d{1,2})?$/'],
        ]);

        $allowed = $this->budgetAccounts(array_values(array_map('strval', $budget->lines()->distinct()->pluck('account_id')->all())))->keyBy('id');
        $amounts = [];
        foreach ($data['amounts'] ?? [] as $accountId => $months) {
            if (! Str::isUuid((string) $accountId) || ! $allowed->has((string) $accountId)) {
                throw ValidationException::withMessages(['amounts' => 'Budget revenue and expense accounts only.']);
            }
            foreach ($months as $period => $amount) {
                if (is_string($amount) && $amount !== '') {
                    $negative = str_starts_with($amount, '-');
                    $minor = $this->amountIn(ltrim($amount, '-'), null, "amounts.{$accountId}.{$period}");
                    $amounts[(string) $accountId][(int) $period] = $negative ? -$minor : $minor;
                }
            }
        }

        $budget->forceFill(['name' => trim((string) $data['name'])])->save();
        $budgets->save($budget, $amounts);

        return back()->with('success', "Budget {$budget->name} saved.");
    }

    /**
     * A revision of an approved budget, to change and approve.
     */
    public function revision(Request $request, Budget $budget, Budgets $budgets): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $revision = $budgets->revise($budget, trim((string) $data['name']), $this->user($request));

        return redirect()->route('budgets.show', $revision)->with('success', "{$revision->name} made: it replaces {$budget->name} once approved.");
    }

    /**
     * A forecast: actuals for months gone, this budget for the rest.
     */
    public function forecast(Request $request, Budget $budget, Budgets $budgets): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $forecast = $budgets->forecast($budget, trim((string) $data['name']), CarbonImmutable::today(), $this->user($request));

        return redirect()->route('budgets.show', $forecast)->with('success', "Forecast {$forecast->name} made.");
    }

    public function destroy(Budget $budget, BudgetApprovals $approvals): RedirectResponse
    {
        $approvals->assertEditable($budget);
        $budget->delete();

        return redirect()->route('budgets.index')->with('success', "Budget {$budget->name} deleted.");
    }

    public function submit(Request $request, Budget $budget, BudgetApprovals $approvals): RedirectResponse
    {
        $approvals->submit($budget, $this->user($request));

        return back()->with('success', "{$budget->name} submitted: someone else approves it.");
    }

    public function approve(Request $request, Budget $budget, BudgetApprovals $approvals): RedirectResponse
    {
        $approvals->approve($budget, $this->user($request));

        return back()->with('success', "{$budget->name} approved: it now counts for budget control.");
    }

    public function returnToDraft(Request $request, Budget $budget, BudgetApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $approvals->returnToDraft($budget, $data['reason'], $this->user($request));

        return back()->with('success', "{$budget->name} returned to draft.");
    }

    public function revise(Request $request, Budget $budget, BudgetApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $approvals->revise($budget, $data['reason'], $this->user($request));

        return back()->with('success', "{$budget->name} is a draft again; it counts once approved again.");
    }

    /**
     * Budget approval on or off (Approval rules, finance.approvals.configure).
     */
    public function approval(Request $request, BudgetApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['budget_approval' => ['required', 'boolean']]);
        $approvals->configure((bool) $data['budget_approval']);

        return back()->with('success', 'Budget approval saved.');
    }

    /**
     * Budget against actual for a range of months of the budget's year.
     */
    public function report(Request $request, Budgets $budgets): Response|StreamedResponse
    {
        $data = $request->validate([
            'budget' => ['nullable', 'uuid'],
            'from' => ['nullable', 'integer', 'min:1', 'max:24'],
            'to' => ['nullable', 'integer', 'min:1', 'max:24'],
            'export' => ['nullable', Rule::in(['report'])],
        ]);

        $all = Budget::query()->with(['year', 'costCentre', 'dimension'])
            ->join('fiscal_years', 'fiscal_years.id', '=', 'budgets.fiscal_year_id')
            ->orderByDesc('fiscal_years.starts_on')->orderBy('budgets.name')
            ->select('budgets.*')->get();
        $budget = isset($data['budget'])
            ? $all->firstWhere('id', $data['budget']) ?? abort(404)
            // The current year's first approved budget, else the latest approved, else any.
            : $all->first(fn (Budget $budget) => $budget->status === Budget::APPROVED && CarbonImmutable::today()->between($budget->year->starts_on, $budget->year->ends_on))
                ?? $all->firstWhere('status', Budget::APPROVED) ?? $all->first();

        $options = $all->map(fn (Budget $budget) => [
            'id' => $budget->id,
            'label' => "{$budget->year->name} · {$budget->name}".($budget->budgetedFor() === null ? '' : " ({$budget->budgetedFor()->label()})")
                .($budget->version === Budget::ORIGINAL ? '' : " · {$budget->version}")
                .($budget->status === Budget::APPROVED ? '' : ' · not approved'),
        ]);

        if ($budget === null) {
            return Inertia::render('reports/budget-vs-actual', ['budgets' => $options, 'budget' => null]);
        }

        $periods = $budget->year->periods;
        // Up to this month when the year is running, else the whole year.
        $current = $periods->first(fn (FiscalPeriod $period) => CarbonImmutable::today()->between($period->starts_on, $period->ends_on));
        $defaultTo = $current instanceof FiscalPeriod ? $current->number : $periods->count();
        $to = $periods->firstWhere('number', (int) ($data['to'] ?? $defaultTo)) ?? $periods->last();
        $from = $periods->firstWhere('number', (int) ($data['from'] ?? 1)) ?? $periods->first();
        if ($from === null || $to === null) {
            abort(404);
        }
        if ($from->number > $to->number) {
            throw ValidationException::withMessages(['from' => 'The first month comes before the last.']);
        }

        $report = $budgets->report($budget, $from, $to);

        if (($data['export'] ?? null) === 'report') {
            $rows = fn (string $section, array $rows) => array_map(fn (array $row) => ['section' => $section] + $row, $rows);

            return XlsxExport::download("budget-vs-actual-{$budget->year->name}-{$budget->name}", [
                'Section' => 'section', 'Code' => 'code', 'Account' => 'name',
            ] + ($report['original'] === null ? [] : ['Original budget' => 'originalMinor']) + [
                'Budget' => 'budgetMinor', 'Actual' => 'actualMinor', 'Variance' => 'varianceMinor', 'Committed' => 'committedMinor', 'Available' => 'availableMinor',
            ], [...$rows('Revenue', $report['revenue']), ...$rows('Expenses', $report['expenses'])]);
        }

        return Inertia::render('reports/budget-vs-actual', [
            'budgets' => $options,
            'budget' => [
                'id' => $budget->id,
                'name' => $budget->name,
                'year' => $budget->year->name,
                'costCentre' => $budget->budgetedFor()?->label(),
                // Its value, to filter the profit and loss by.
                'scope' => ($value = $budget->budgetedFor()) === null ? null : ['kind' => $value->kind, 'id' => $value->id],
                'version' => $budget->version,
            ],
            'periods' => $periods->map(fn (FiscalPeriod $period) => ['number' => $period->number, 'label' => $period->label()]),
            'from' => $from->number,
            'to' => $to->number,
            'fromDate' => $from->starts_on->toDateString(),
            'toDate' => $to->ends_on->toDateString(),
        ] + $report);
    }

    /**
     * Open revenue and expense accounts, and closed ones the budget uses.
     *
     * @param  list<string>  $used
     * @return Collection<int, Account>
     */
    private function budgetAccounts(array $used): Collection
    {
        return Account::query()
            ->whereIn('type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->where(fn ($query) => $query->where('active', true)->orWhereIn('id', $used))
            ->orderBy('code')
            ->get();
    }
}
