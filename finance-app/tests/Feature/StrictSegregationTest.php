<?php

use App\Models\AuditEvent;
use App\Models\PayrollRun;
use App\Models\Workspace;

/*
| Strict separation of duties (RFQ 5.14.05, 5.14.18): on, it also stops whoever
| prepared a request below the approval limit, or prepared, reviewed or approved
| a payroll, from paying it out. Three separate users.
*/

function ssStrict(bool $on): void
{
    test()->asTenant('acme', fn () => Workspace::current()->forceFill(['strict_segregation' => $on])->save());
}

function ssRun(): PayrollRun
{
    return test()->asTenant('acme', fn () => PayrollRun::query()->sole());
}

beforeEach(function () {
    $this->travelTo('2026-03-20 09:00');
    $this->preparer = $this->platformUser(['name' => 'Preparer']);
    $this->approver = $this->platformUser(['name' => 'Approver']);
    $this->payer = $this->platformUser(['name' => 'Payer']);
    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->preparer, features: ['finance.payroll']);
    payrollSetUpRules();
    payrollEmployee('Akol');
    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve', 'finance.payroll.runs.pay'], user: $this->approver, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', 'payroll/runs/'.ssRun()->id.'/approve'))->assertSessionHasNoErrors();
});

it('lets the approver of a payroll pay it out when strict separation is off, as before', function () {
    ssStrict(false);

    $this->post($this->workspaceUrl('acme', 'payroll/runs/'.ssRun()->id.'/pay'), ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasNoErrors();
});

it('stops whoever prepared or approved a payroll from paying it out, and lets a third person', function () {
    ssStrict(true);
    $url = $this->workspaceUrl('acme', 'payroll/runs/'.ssRun()->id.'/pay');

    $this->post($url, ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasErrors('run');

    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->preparer, features: ['finance.payroll']);
    $this->post($url, ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasErrors('run');
    expect(ssRun()->payments()->count())->toBe(0);

    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.pay'], user: $this->payer, features: ['finance.payroll']);
    $this->post($url, ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasNoErrors();
    expect(ssRun()->payments()->count())->toBe(1);
});

it('changes the setting only with approvals.configure, and audits it', function () {
    $this->actingAsMember('acme', ['finance.approvals.view'], user: $this->platformUser(['name' => 'Auditor']));
    $this->put($this->workspaceUrl('acme', 'approval-rules/segregation'), ['strict' => '1'])->assertForbidden();

    $this->actingAsMember('acme', ['finance.approvals.configure'], user: $this->platformUser(['name' => 'Admin']));
    $this->put($this->workspaceUrl('acme', 'approval-rules/segregation'), ['strict' => '1'])->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => Workspace::current()->strict_segregation))->toBeTrue()
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'approval_rules.segregation_changed')->count()))->toBe(1);
});
