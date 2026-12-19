<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Budget;
use App\Models\BudgetTemplate;
use App\Models\DimensionValue;
use App\Models\FiscalYear;

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->actingAsMember('acme', ['finance.budgets.manage', 'finance.reports.view', 'finance.accounts.manage', 'finance.accounts.view', 'finance.periods.manage']);
    $this->post(tplUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
});

function tplUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function tplLine(string $code, string $category, string $share, bool $indirect = false): array
{
    return [
        'account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id),
        'category' => $category, 'share' => $share, 'indirect' => $indirect ? '1' : '0',
    ];
}

it('keeps a donor layout, refuses shares that are not 100% or indirect costs over the limit, and versions changes', function () {
    $lines = [tplLine('6000', 'Premises', '60'), tplLine('6200', 'Utilities', '30'), tplLine('6900', 'Overheads', '10', true)];

    $this->post(tplUrl('budget-templates'), ['name' => 'Donor A', 'lines' => [tplLine('6000', 'Premises', '60')]])->assertSessionHasErrors('lines');
    $this->post(tplUrl('budget-templates'), ['name' => 'Donor A', 'indirect_limit' => '7', 'lines' => $lines])->assertSessionHasErrors('lines');
    $this->post(tplUrl('budget-templates'), ['name' => 'Donor A', 'lines' => [tplLine('4000', 'Sales', '100')]])->assertSessionHasErrors('lines');
    $this->post(tplUrl('budget-templates'), ['name' => 'Donor A', 'indirect_limit' => '10', 'lines' => $lines])->assertSessionHasNoErrors();

    $first = $this->asTenant('acme', fn () => BudgetTemplate::query()->sole());
    $this->post(tplUrl("budget-templates/{$first->id}/version"), ['name' => 'Donor A', 'indirect_limit' => '10', 'lines' => [tplLine('6000', 'Premises', '90'), tplLine('6900', 'Overheads', '10', true)]])->assertSessionHasNoErrors();

    $this->asTenant('acme', function () use ($first) {
        expect(BudgetTemplate::query()->where('name', 'Donor A')->count())->toBe(2)
            ->and($first->refresh()->active)->toBeFalse()
            ->and(BudgetTemplate::query()->where('version', 2)->sole()->active)->toBeTrue()
            ->and(AuditEvent::query()->whereIn('action', ['budget_template.created', 'budget_template.versioned'])->count())->toBe(2);
    });
    // A set-aside version cannot be used.
    $year = $this->asTenant('acme', fn () => FiscalYear::query()->orderBy('starts_on')->first());
    $this->post(tplUrl("budget-templates/{$first->id}/apply"), ['fiscal_year_id' => $year->id, 'name' => 'Old', 'total' => '1000'])->assertSessionHasErrors('template');
});

it('makes a draft budget from a template, spreading the total by share and month, for a project', function () {
    $this->post(tplUrl('dimensions'), ['kind' => 'project', 'code' => 'WASH', 'name' => 'Water'])->assertSessionHasNoErrors();
    $project = $this->asTenant('acme', fn () => DimensionValue::query()->where('code', 'WASH')->sole());
    $this->post(tplUrl('budget-templates'), ['name' => 'Donor A', 'lines' => [tplLine('6000', 'Premises', '66.67'), tplLine('6200', 'Utilities', '33.33')]])->assertSessionHasNoErrors();
    $template = $this->asTenant('acme', fn () => BudgetTemplate::query()->sole());
    $year = $this->asTenant('acme', fn () => FiscalYear::query()->orderBy('starts_on')->first());

    $this->post(tplUrl("budget-templates/{$template->id}/apply"), ['fiscal_year_id' => $year->id, 'name' => 'Water 2026', 'scope_id' => $project->id, 'total' => '1000'])->assertSessionHasNoErrors();

    $this->asTenant('acme', function () use ($project) {
        $budget = Budget::query()->where('name', 'Water 2026')->sole();
        $months = $budget->year->periods()->count();
        $total = (int) $budget->lines()->sum('amount_minor');
        $premises = (int) $budget->lines()->where('account_id', Account::query()->where('code', '6000')->sole()->id)->sum('amount_minor');

        expect($budget->dimension_value_id)->toBe($project->id)
            ->and($total)->toBe(100_000)
            ->and($premises)->toBe(66_670)
            ->and($budget->lines()->count())->toBe(2 * $months);
    });
    $this->actingAsMember('acme', ['finance.reports.view']);
    $this->get(tplUrl('budget-templates'))->assertForbidden();
});
