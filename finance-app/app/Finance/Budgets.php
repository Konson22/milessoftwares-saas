<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\DimensionValue;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Budgets: a planned amount per revenue or expense account and month of a
 * financial year, compared with the profit and loss. A budget for a cost
 * centre, project, activity, fund or grant is compared with the lines
 * tagged with it (or a value under it) only.
 *
 * Versions, the usual way: the original; a revision, a copy of an approved
 * budget that replaces it for budget control once approved (the original
 * is kept, and shown next to it); a forecast, actuals for months gone and
 * the budget for the rest, for reports only.
 */
class Budgets
{
    /** Early warning: a spending line is "near" its budget from this share of it. shortcut: one share for the whole workspace; make it a setting when an organization asks for its own. */
    public const WARN_AT_PERCENT = 80;

    public function __construct(
        private readonly Statements $statements,
        private readonly BudgetApprovals $approvals,
        private readonly Audit $audit,
        private readonly BudgetControl $control,
    ) {}

    /**
     * A new budget, empty or filled from the previous year's actuals month by
     * month, raised or lowered by a percentage.
     *
     * @throws ValidationException when the name is taken, or there is no year to copy
     */
    public function create(FiscalYear $year, string $name, ?DimensionValue $scope, bool $copyActuals, string $upliftPercent, User $by): Budget
    {
        return DB::transaction(function () use ($year, $name, $scope, $copyActuals, $upliftPercent, $by) {
            $this->assertNameFree($year, $name);

            $budget = Budget::query()->create([
                'fiscal_year_id' => $year->id,
                'name' => $name,
                'cost_centre_id' => $scope?->kind === DimensionValue::COST_CENTRE ? $scope->id : null,
                'dimension_value_id' => $scope !== null && $scope->kind !== DimensionValue::COST_CENTRE ? $scope->id : null,
                'created_by' => $by->id,
                'status' => $this->approvals->initialStatus(),
            ]);

            if ($copyActuals) {
                $this->save($budget, $this->actualsOfYearBefore($year, $scope, $upliftPercent));
            }

            return $budget;
        });
    }

    /**
     * A revision of an approved budget: its copy, to change and approve.
     * Until it is approved the budget it revises keeps controlling spending;
     * then the revision does. One revision at a time.
     *
     * @throws ValidationException when the budget is not approved, is a forecast or replaced, or has a revision under way
     */
    public function revise(Budget $source, string $name, User $by): Budget
    {
        return DB::transaction(function () use ($source, $name, $by) {
            $locked = Budget::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Budget::APPROVED || $locked->version === Budget::FORECAST) {
                throw ValidationException::withMessages(['budget' => 'Only an approved budget (not a forecast) is revised.']);
            }
            $later = Budget::query()->where('revises_id', $locked->id)->where('version', Budget::REVISED)->first();
            if ($later !== null) {
                throw ValidationException::withMessages(['budget' => $later->status === Budget::APPROVED
                    ? "{$locked->name} was replaced by {$later->name}: revise that one."
                    : "{$later->name} is already a revision of {$locked->name} under way."]);
            }

            return $this->copy($locked, $name, Budget::REVISED, $this->amounts($locked), $by);
        });
    }

    /**
     * A forecast from a budget: what was posted in the months already over
     * (before $today's month) and the budget for the months to come. For
     * reports only, it never controls spending.
     *
     * @throws ValidationException when the name is taken
     */
    public function forecast(Budget $source, string $name, CarbonImmutable $today, User $by): Budget
    {
        return DB::transaction(function () use ($source, $name, $today, $by) {
            $source->loadMissing('year.periods');
            $amounts = $this->amounts($source);
            $filter = $this->dimensions($source);
            foreach ($source->year->periods as $period) {
                if ($period->ends_on->greaterThanOrEqualTo($today->startOfMonth())) {
                    continue;
                }
                // A month gone: its actuals replace the plan.
                foreach (array_keys($amounts) as $accountId) {
                    unset($amounts[$accountId][$period->number]);
                }
                $report = $this->statements->profitAndLoss($period->starts_on, $period->ends_on, $filter);
                foreach ([...$report['revenue'], ...$report['expenses']] as $row) {
                    $amounts[$row['id']][$period->number] = $row['amountMinor'];
                }
            }

            return $this->copy($source, $name, Budget::FORECAST, $amounts, $by);
        });
    }

    /**
     * Replaces the budget's amounts. Zero amounts are not kept.
     *
     * @param  array<string, array<int, int>>  $amounts  account id => period number => amount
     */
    public function save(Budget $budget, array $amounts): void
    {
        $periods = $budget->year->periods()->count();

        DB::transaction(function () use ($budget, $amounts, $periods) {
            $budget->lines()->delete();

            foreach ($amounts as $accountId => $months) {
                foreach ($months as $period => $amount) {
                    if ($amount !== 0 && $period >= 1 && $period <= $periods) {
                        $budget->lines()->create(['account_id' => $accountId, 'period' => $period, 'amount_minor' => $amount]);
                    }
                }
            }

            $budget->touch();
        });
    }

    /**
     * Budget against actual for months $from to $to of the budget's year.
     * The actual column is the profit and loss of those months (for the
     * budget's cost centre, if it has one).
     *
     * For a revision, originalMinor is the original budget's figure (null
     * otherwise). Expenses add what is committed (BudgetControl::committed)
     * and what is left available: budget less actual less committed.
     *
     * @return array{
     *     revenue: list<array{id: string, code: string, name: string, originalMinor: int|null, budgetMinor: int, actualMinor: int, varianceMinor: int, favourable: bool, committedMinor: int, availableMinor: int|null}>,
     *     expenses: list<array{id: string, code: string, name: string, originalMinor: int|null, budgetMinor: int, actualMinor: int, varianceMinor: int, favourable: bool, committedMinor: int, availableMinor: int|null}>,
     *     revenue_total: array{originalMinor: int|null, budgetMinor: int, actualMinor: int, varianceMinor: int, favourable: bool, committedMinor: int, availableMinor: int|null},
     *     expenses_total: array{originalMinor: int|null, budgetMinor: int, actualMinor: int, varianceMinor: int, favourable: bool, committedMinor: int, availableMinor: int|null},
     *     profit: array{originalMinor: int|null, budgetMinor: int, actualMinor: int, varianceMinor: int, favourable: bool},
     *     original: string|null,
     * }
     */
    public function report(Budget $budget, FiscalPeriod $from, FiscalPeriod $to): array
    {
        $actual = $this->statements->profitAndLoss($from->starts_on, $to->ends_on, $this->dimensions($budget));
        $actualByAccount = array_column([...$actual['revenue'], ...$actual['expenses']], 'amountMinor', 'id');
        $budgeted = $this->totals($budget, $from, $to);
        $original = $this->original($budget);
        $originals = $original === null ? null : $this->totals($original, $from, $to);
        $committed = $this->control->committed($budget, $from->starts_on, $to->ends_on);

        $sections = [];
        $totals = [];
        foreach (['revenue' => AccountType::Revenue, 'expenses' => AccountType::Expense] as $key => $type) {
            $rows = [];
            foreach (Account::query()->where('type', $type)->orderBy('code')->get() as $account) {
                $planned = $budgeted[$account->id] ?? 0;
                $spent = $actualByAccount[$account->id] ?? 0;
                $first = $originals === null ? null : ($originals[$account->id] ?? 0);
                $held = $type === AccountType::Expense ? ($committed[$account->id] ?? 0) : 0;
                if ($planned !== 0 || $spent !== 0 || $held !== 0 || ($first ?? 0) !== 0) {
                    $rows[] = ['id' => $account->id, 'code' => $account->code, 'name' => $account->name, 'originalMinor' => $first]
                        + self::compare($planned, $spent, $type === AccountType::Revenue)
                        + ['committedMinor' => $held, 'availableMinor' => $type === AccountType::Expense ? $planned - $spent - $held : null]
                        + ['warning' => $type === AccountType::Expense ? self::warning($planned, $spent + $held) : null];
                }
            }
            $sections[$key] = $rows;
            $totals[$key] = ['originalMinor' => $originals === null ? null : array_sum(array_column($rows, 'originalMinor'))]
                + self::compare(array_sum(array_column($rows, 'budgetMinor')), array_sum(array_column($rows, 'actualMinor')), $type === AccountType::Revenue)
                + ['committedMinor' => array_sum(array_column($rows, 'committedMinor')), 'availableMinor' => $type === AccountType::Expense ? array_sum(array_column($rows, 'availableMinor')) : null];
        }

        return [
            'revenue' => $sections['revenue'],
            'expenses' => $sections['expenses'],
            'revenue_total' => $totals['revenue'],
            'expenses_total' => $totals['expenses'],
            'profit' => ['originalMinor' => $originals === null ? null : $totals['revenue']['originalMinor'] - $totals['expenses']['originalMinor']] + self::compare(
                $totals['revenue']['budgetMinor'] - $totals['expenses']['budgetMinor'],
                $totals['revenue']['actualMinor'] - $totals['expenses']['actualMinor'],
                true,
            ),
            'original' => $original?->name,
        ];
    }

    /**
     * Spending (posted plus waiting payments) against a line's budget: "over" past it,
     * "near" from WARN_AT_PERCENT of it, else null. A line with no budget is not judged here.
     */
    public static function warning(int $budget, int $used): ?string
    {
        if ($budget <= 0) {
            return null;
        }

        return $used > $budget ? 'over' : ($used * 100 >= $budget * self::WARN_AT_PERCENT ? 'near' : null);
    }

    /**
     * The original a revision (or a revision of a revision) started from;
     * null for an original or a forecast.
     */
    public function original(Budget $budget): ?Budget
    {
        if ($budget->version !== Budget::REVISED) {
            return null;
        }
        $current = $budget;
        // Revisions only point back to older budgets; the cap is a guard.
        for ($depth = 0; $current->revises_id !== null && $depth < 50; $depth++) {
            $current = Budget::query()->findOrFail($current->revises_id);
        }

        return $current->is($budget) ? null : $current;
    }

    /**
     * @return array<string, int> account id => total for the months
     */
    private function totals(Budget $budget, FiscalPeriod $from, FiscalPeriod $to): array
    {
        $totals = [];
        foreach (BudgetLine::query()->where('budget_id', $budget->id)->whereBetween('period', [$from->number, $to->number])
            ->groupBy('account_id')->selectRaw('account_id, SUM(amount_minor) AS total')->toBase()->get() as $row) {
            $totals[(string) $row->account_id] = (int) $row->total;
        }

        return $totals;
    }

    /**
     * @return array<string, array<int, int>> account id => period => amount
     */
    private function amounts(Budget $budget): array
    {
        $amounts = [];
        foreach (BudgetLine::query()->where('budget_id', $budget->id)->get() as $line) {
            $amounts[$line->account_id][$line->period] = $line->amount_minor;
        }

        return $amounts;
    }

    /**
     * @param  array<string, array<int, int>>  $amounts
     */
    private function copy(Budget $source, string $name, string $version, array $amounts, User $by): Budget
    {
        $source->loadMissing('year');
        $this->assertNameFree($source->year, $name);
        $budget = Budget::query()->create([
            'fiscal_year_id' => $source->fiscal_year_id,
            'name' => $name,
            'cost_centre_id' => $source->cost_centre_id,
            'dimension_value_id' => $source->dimension_value_id,
            'version' => $version,
            'revises_id' => $source->id,
            'created_by' => $by->id,
            'status' => $this->approvals->initialStatus(),
        ]);
        $this->save($budget, $amounts);
        $this->audit->record("budget.{$version}_created", $budget, null, ['from' => $source->name], $by);

        return $budget;
    }

    /**
     * @throws ValidationException
     */
    private function assertNameFree(FiscalYear $year, string $name): void
    {
        if (Budget::query()->where('fiscal_year_id', $year->id)->where('name', $name)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['name' => "{$year->name} already has a budget called {$name}."]);
        }
    }

    /**
     * The previous year's profit and loss, month by month (matched by month
     * number), changed by a percentage.
     *
     * @return array<string, array<int, int>>
     */
    private function actualsOfYearBefore(FiscalYear $year, ?DimensionValue $scope, string $upliftPercent): array
    {
        $previous = FiscalYear::query()->whereDate('ends_on', '<', $year->starts_on)->orderByDesc('starts_on')->first();
        if ($previous === null) {
            throw ValidationException::withMessages(['copy' => "There is no year before {$year->name} to copy."]);
        }
        if (! is_numeric($upliftPercent)) {
            throw ValidationException::withMessages(['uplift' => 'The change is a percentage, such as 5 or -2.5.']);
        }
        $factor = bcdiv(bcadd('100', $upliftPercent, 6), '100', 8);
        $dimensions = $scope === null ? [] : [$scope->kind => $scope->id];

        $amounts = [];
        foreach ($previous->periods as $period) {
            $report = $this->statements->profitAndLoss($period->starts_on, $period->ends_on, $dimensions);
            foreach ([...$report['revenue'], ...$report['expenses']] as $row) {
                $amounts[$row['id']][$period->number] = self::scale($row['amountMinor'], $factor);
            }
        }

        return $amounts;
    }

    /**
     * @param  numeric-string  $factor
     */
    private static function scale(int $minor, string $factor): int
    {
        $value = bcmul((string) $minor, $factor, 8);

        // Half away from zero: bcadd with scale 0 truncates toward zero.
        return (int) bcadd($value, str_starts_with($value, '-') ? '-0.5' : '0.5', 0);
    }

    /**
     * @return array<string, string>
     */
    private function dimensions(Budget $budget): array
    {
        $value = $budget->budgetedFor();

        return $value === null ? [] : [$value->kind => $value->id];
    }

    /**
     * Over budget is good for income and bad for spending.
     *
     * @return array{budgetMinor: int, actualMinor: int, varianceMinor: int, favourable: bool}
     */
    private static function compare(int $budget, int $actual, bool $income): array
    {
        $variance = $actual - $budget;

        return ['budgetMinor' => $budget, 'actualMinor' => $actual, 'varianceMinor' => $variance, 'favourable' => $income ? $variance >= 0 : $variance <= 0];
    }
}
