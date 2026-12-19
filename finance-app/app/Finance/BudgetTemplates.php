<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetTemplate;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reusable donor budget layouts. A template lists expense accounts with a
 * category name and a share of the total (the shares make 100%), may cap the
 * share of indirect lines, and is versioned: a change is a new version, the old
 * one is kept and set aside. Using a template makes an ordinary draft budget
 * (App\Finance\Budgets) for a year and, optionally, a project or grant, with the
 * total spread by share and evenly over the year's months. Nothing donor-specific
 * is built in: each organization defines its donors' layouts.
 */
class BudgetTemplates
{
    public function __construct(private readonly Budgets $budgets, private readonly Audit $audit) {}

    /**
     * @param  array{name: string, donor_id?: string|null, indirect_limit_bp?: int|null, notes?: string|null}  $data
     * @param  list<array{account_id: string, category: string, share_bp: int, indirect?: bool}>  $lines
     */
    public function create(array $data, array $lines, User $by, int $version = 1): BudgetTemplate
    {
        $this->check($data['indirect_limit_bp'] ?? null, $lines);

        return DB::transaction(function () use ($data, $lines, $by, $version) {
            if (BudgetTemplate::query()->where('name', $data['name'])->where('version', $version)->exists()) {
                throw ValidationException::withMessages(['name' => "A template called {$data['name']} already exists."]);
            }
            $template = BudgetTemplate::query()->create([
                'name' => $data['name'], 'version' => $version, 'donor_id' => $data['donor_id'] ?? null,
                'indirect_limit_bp' => $data['indirect_limit_bp'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => $by->id,
            ]);
            foreach ($lines as $position => $line) {
                $template->lines()->create([
                    'account_id' => $line['account_id'], 'category' => $line['category'], 'share_bp' => $line['share_bp'],
                    'indirect' => $line['indirect'] ?? false, 'position' => $position,
                ]);
            }
            $this->audit->record($version === 1 ? 'budget_template.created' : 'budget_template.versioned', $template, null, ['version' => $version, 'lines' => count($lines)], $by);

            return $template;
        });
    }

    /**
     * Saves changes as the next version of the template and sets the old one aside.
     *
     * @param  array{name: string, donor_id?: string|null, indirect_limit_bp?: int|null, notes?: string|null}  $data
     * @param  list<array{account_id: string, category: string, share_bp: int, indirect?: bool}>  $lines
     */
    public function newVersion(BudgetTemplate $template, array $data, array $lines, User $by): BudgetTemplate
    {
        return DB::transaction(function () use ($template, $data, $lines, $by) {
            $latest = (int) BudgetTemplate::query()->where('name', $template->name)->lockForUpdate()->max('version');
            $new = $this->create(['name' => $template->name] + $data, $lines, $by, $latest + 1);
            BudgetTemplate::query()->where('name', $template->name)->where('id', '!=', $new->id)->update(['active' => false]);

            return $new;
        });
    }

    /**
     * A draft budget from the template: $totalMinor spread by share, each line
     * evenly over the year's months (the odd cents in the first month).
     */
    public function apply(BudgetTemplate $template, FiscalYear $year, string $name, ?DimensionValue $scope, int $totalMinor, User $by): Budget
    {
        if (! $template->active) {
            throw ValidationException::withMessages(['template' => 'This version is set aside: use the latest version.']);
        }
        if ($totalMinor <= 0) {
            throw ValidationException::withMessages(['total' => 'The total must be more than zero.']);
        }

        return DB::transaction(function () use ($template, $year, $name, $scope, $totalMinor, $by) {
            $budget = $this->budgets->create($year, $name, $scope, false, '0', $by);
            $months = max(1, $year->periods()->count());
            $lines = $template->lines()->get();
            $amounts = [];
            $left = $totalMinor;
            foreach ($lines as $i => $line) {
                $share = $i === $lines->count() - 1 ? $left : intdiv($totalMinor * $line->share_bp, 10_000);
                $left -= $share;
                for ($month = 1; $month <= $months; $month++) {
                    $amounts[$line->account_id][$month] = intdiv($share, $months) + ($month === 1 ? $share % $months : 0);
                }
            }
            $this->budgets->save($budget, $amounts);
            $this->audit->record('budget_template.applied', $template, null, ['budget' => $budget->name, 'total_minor' => $totalMinor], $by);

            return $budget;
        });
    }

    /**
     * @param  list<array{account_id: string, category: string, share_bp: int, indirect?: bool}>  $lines
     */
    private function check(?int $indirectLimitBp, array $lines): void
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one budget category.']);
        }
        if (array_sum(array_column($lines, 'share_bp')) !== 10_000) {
            throw ValidationException::withMessages(['lines' => 'The shares must add up to 100%.']);
        }
        $accounts = Account::query()->whereIn('id', array_column($lines, 'account_id'))->pluck('type', 'id');
        foreach ($lines as $line) {
            if (($accounts[$line['account_id']] ?? null) !== AccountType::Expense) {
                throw ValidationException::withMessages(['lines' => "{$line['category']}: choose an expense account."]);
            }
        }
        $indirect = array_sum(array_map(fn (array $line) => ($line['indirect'] ?? false) ? $line['share_bp'] : 0, $lines));
        if ($indirectLimitBp !== null && $indirect > $indirectLimitBp) {
            throw ValidationException::withMessages(['lines' => 'Indirect costs are '.($indirect / 100).'%, above the limit of '.($indirectLimitBp / 100).'%.']);
        }
    }
}
