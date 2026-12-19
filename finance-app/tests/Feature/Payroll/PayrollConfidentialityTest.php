<?php

use App\Models\FiscalPeriod;
use App\Models\PayrollRun;
use App\Models\Payslip;

beforeEach(function () {
    $this->travelTo('2026-03-20 09:00');
    $this->officer = $this->platformUser(['name' => 'Officer']);
    $this->approver = $this->platformUser(['name' => 'Approver']);
    $this->actingAsMember('acme', [...PAYROLL_ALL, 'finance.periods.manage'], user: $this->officer, features: ['finance.payroll']);
    payrollSetUpRules();
});

function confidentialRun(): PayrollRun
{
    payrollEmployee('Akol');
    test()->post(test()->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => PayrollRun::query()->sole());
}

it('keeps pay from every Finance role: none of them opens a payroll page, document or export', function () {
    $run = confidentialRun();
    $payslip = $this->asTenant('acme', fn () => Payslip::query()->sole());

    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    $financeOnly = collect($catalog['roles'])
        ->reject(fn ($role) => str_starts_with($role['key'], 'payroll_'))
        ->flatMap(fn ($role) => $role['permissions'])
        ->unique()->values()->all();
    expect($financeOnly)->not->toBeEmpty()->and(array_filter($financeOnly, fn ($key) => str_starts_with($key, 'finance.payroll.')))->toBe([]);

    // Every non-payroll permission at once, on a plan that includes payroll.
    $this->actingAsMember('acme', $financeOnly, features: ['finance.payroll']);

    foreach ([
        'payroll', 'payroll/employees', 'payroll/runs', "payroll/runs/{$run->id}", "payroll/runs/{$run->id}?export=instructions",
        "payroll/runs/{$run->id}/payslips/{$payslip->id}", "payroll/runs/{$run->id}/payslips/{$payslip->id}/pdf",
        "payroll/runs/{$run->id}/payslips.pdf", 'payroll/audit', 'payroll/settings',
    ] as $path) {
        $this->get($this->workspaceUrl('acme', $path))->assertForbidden();
    }
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertForbidden();
    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-04', 'pay_date' => '2026-04-28'])->assertForbidden();
});

it('shows no payroll when the plan does not include it, whatever the permissions', function () {
    $this->actingAsMember('acme', PAYROLL_ALL);

    $this->get($this->workspaceUrl('acme', 'payroll/employees'))->assertNotFound();
    $this->get($this->workspaceUrl('acme', 'payroll/runs'))->assertNotFound();
});

it('refuses to approve a month the books have locked, with nothing half done', function () {
    $run = confidentialRun();

    $this->post($this->workspaceUrl('acme', 'periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    foreach (['2026-01-01', '2026-02-01', '2026-03-01'] as $start) {
        $period = $this->asTenant('acme', fn () => FiscalPeriod::query()->whereDate('starts_on', $start)->sole());
        $this->post($this->workspaceUrl('acme', "periods/{$period->id}/lock"))->assertSessionHasNoErrors();
    }

    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve'], user: $this->approver, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))
        ->assertSessionHasErrors(['run' => 'The books refused this entry: The books are locked up to 31 Mar 2026; date it 1 Apr 2026 or later.']);

    expect($this->asTenant('acme', fn () => PayrollRun::query()->sole()->status))->toBe(PayrollRun::DRAFT)
        ->and(payrollJournals())->toBe([]);
});
