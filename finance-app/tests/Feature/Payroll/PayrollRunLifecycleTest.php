<?php

use App\Models\DimensionValue;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\PayrollAuditEvent;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\RunAdjustment;
use App\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-03-20 09:00');
    $this->officer = $this->platformUser(['name' => 'Officer']);
    $this->reviewer = $this->platformUser(['name' => 'Reviewer']);
    $this->approver = $this->platformUser(['name' => 'Approver']);
    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    payrollSetUpRules();
});

function lifecycleRun(): PayrollRun
{
    return test()->asTenant('acme', fn () => PayrollRun::query()->where('status', '!=', PayrollRun::REVERSED)->sole());
}

function preparedAndApproved(): PayrollRun
{
    test()->actingAsMember('acme', PAYROLL_ALL, user: test()->officer, features: ['finance.payroll']);
    test()->post(test()->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
    $run = lifecycleRun();
    test()->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve', 'finance.payroll.runs.pay'], user: test()->approver, features: ['finance.payroll']);
    test()->post(test()->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertSessionHasNoErrors();

    return lifecycleRun();
}

it('keeps the currency the run was prepared in', function () {
    payrollEmployee('Akol');
    $run = preparedAndApproved();

    expect($run->currency)->toBe('SSP');

    // The organization changes currency later: the run and its events do not.
    $this->asTenant('acme', fn () => Workspace::current()->forceFill(['currency' => 'USD'])->save());
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasNoErrors();

    expect(array_column(payrollJournals(), 'type'))->toBe(['finance.payroll.posted', 'finance.payroll.paid']);
});

it('lets someone other than the preparer review, and a recalculation clears the review', function () {
    payrollEmployee('Akol');
    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
    $run = lifecycleRun();

    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/review"))->assertSessionHasErrors(['run' => 'Someone other than whoever prepared this payroll must review it.']);

    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.review'], user: $this->reviewer, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/review"))->assertSessionHasNoErrors();
    expect(lifecycleRun())->status->toBe(PayrollRun::REVIEWED)->reviewed_by->toBe($this->reviewer->id);
    // Reviewing is not approving.
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertForbidden();

    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/recalculate"))->assertSessionHasNoErrors();
    expect(lifecycleRun())->status->toBe(PayrollRun::DRAFT)->reviewed_by->toBeNull();

    // A reviewed run is approved like a draft one.
    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.review'], user: $this->reviewer, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/review"))->assertSessionHasNoErrors();
    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve'], user: $this->approver, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertSessionHasNoErrors();
    expect(lifecycleRun()->status)->toBe(PayrollRun::APPROVED);
});

it('pays some payslips first and the rest later, one Finance payment per batch', function () {
    payrollEmployee('Akol');
    payrollEmployee('Nyandeng', salary: '50000');
    $run = preparedAndApproved();
    [$akol, $nyandeng] = $this->asTenant('acme', fn () => Payslip::query()->orderBy('employee_number')->get()->all());

    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'bank', 'paid_on' => '2026-03-27', 'reference' => 'BATCH-77', 'payslips' => [$akol->id]])->assertSessionHasNoErrors();
    expect(lifecycleRun())->status->toBe(PayrollRun::PART_PAID)->paid_minor->toBe($akol->net_minor);

    // Paid once only.
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'bank', 'paid_on' => '2026-03-27', 'payslips' => [$akol->id]])->assertSessionHasErrors('payslips');
    // A reversal is no longer possible once pay went out.
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/reverse"), ['reason' => 'Wrong month'])->assertSessionHasErrors('run');

    // Everyone not paid yet.
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'mobile_money', 'paid_on' => '2026-03-28'])->assertSessionHasNoErrors();
    $paid = lifecycleRun();
    expect($paid)->status->toBe(PayrollRun::PAID)->paid_minor->toBe($run->net_minor)->payment_method->toBe('mobile_money');

    $payments = $this->asTenant('acme', fn () => PayrollPayment::query()->orderBy('number')->get());
    expect($payments->pluck('number')->all())->toBe(['PR-00001-P1', 'PR-00001-P2'])
        ->and($payments->pluck('headcount')->all())->toBe([1, 1])
        ->and($payments->first()->reference)->toBe('BATCH-77');

    $paid = array_slice(payrollJournals(), 1);
    expect(array_column($paid, 'type'))->toBe(['finance.payroll.paid', 'finance.payroll.paid'])
        ->and(array_column($paid, 'reference'))->toBe(['PR-00001-P1', 'PR-00001-P2'])
        ->and(array_column($paid, 'debit'))->toBe([$akol->net_minor, $nyandeng->net_minor]);

    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasErrors('run');
});

it('downloads payment instructions with account details for the payslips not paid yet', function () {
    $akol = payrollEmployee('Akol');
    payrollEmployee('Nyandeng', salary: '50000');
    $this->put($this->workspaceUrl('acme', "payroll/employees/{$akol->id}/payment-details"), ['method' => 'bank', 'bank_name' => 'Ivory Bank', 'account_name' => 'Akol Deng', 'account_number' => '0012345'])->assertSessionHasNoErrors();
    $run = preparedAndApproved();

    $text = xlsxText($this->get($this->workspaceUrl('acme', "payroll/runs/{$run->id}?export=instructions"))->assertOk()->streamedContent());
    expect($text)->toContain('Ivory Bank')->toContain('0012345')->toContain('Nyandeng Deng')->toContain('Not set');

    $akolSlip = $this->asTenant('acme', fn () => Payslip::query()->where('employee_id', $akol->id)->sole());
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'bank', 'paid_on' => '2026-03-28', 'payslips' => [$akolSlip->id]])->assertSessionHasNoErrors();

    expect(xlsxText($this->get($this->workspaceUrl('acme', "payroll/runs/{$run->id}?export=instructions"))->streamedContent()))->not->toContain('0012345');
    $batch = $this->asTenant('acme', fn () => PayrollPayment::query()->sole());
    expect(xlsxText($this->get($this->workspaceUrl('acme', "payroll/runs/{$run->id}?export=instructions&payment={$batch->id}"))->streamedContent()))
        ->toContain('0012345')->not->toContain('Nyandeng');
});

it('reverses an approved run nobody was paid from, and the month can be prepared again', function () {
    payrollEmployee('Akol');
    $run = preparedAndApproved();

    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/reverse"), [])->assertSessionHasErrors('reason');
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/reverse"), ['reason' => 'Prepared before the March pay rise'])->assertSessionHasNoErrors();

    $reversed = $this->asTenant('acme', fn () => PayrollRun::query()->whereKey($run->id)->sole());
    expect($reversed)->status->toBe(PayrollRun::REVERSED)->reversed_by->toBe($this->approver->id)->reversal_reason->toBe('Prepared before the March pay rise');

    $journals = payrollJournals();
    expect($journals[0])->toMatchArray(['type' => 'finance.payroll.posted', 'reversed' => true])
        ->and($journals[1]['type'])->toBe('finance.payroll.reversed');

    // Nothing more happens to it.
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasErrors('run');
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/reverse"), ['reason' => 'Again'])->assertSessionHasErrors('run');

    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
    expect(lifecycleRun())->number->toBe('PR-00002')->status->toBe(PayrollRun::DRAFT);
});

it('keeps an audit trail of runs, pay and settings, shown to those allowed', function () {
    $akol = payrollEmployee('Akol');
    $this->put($this->workspaceUrl('acme', "payroll/employees/{$akol->id}/payment-details"), ['method' => 'mobile_money', 'mobile_number' => '+211912345678'])->assertSessionHasNoErrors();
    $run = preparedAndApproved();
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/pay"), ['method' => 'cash', 'paid_on' => '2026-03-28'])->assertSessionHasNoErrors();

    $actions = $this->asTenant('acme', fn () => PayrollAuditEvent::query()->orderBy('created_at')->orderBy('id')->pluck('action')->all());
    expect($actions)->toContain('settings.rule_added', 'employee.added', 'employee.pay_set', 'employee.payment_details_changed', 'run.prepared', 'run.approved', 'run.paid');

    $details = $this->asTenant('acme', fn () => PayrollAuditEvent::query()->where('action', 'employee.payment_details_changed')->sole()->details);
    // Never the account itself.
    expect($details)->toBe(['method' => 'mobile_money']);

    $approved = $this->asTenant('acme', fn () => PayrollAuditEvent::query()->where('action', 'run.approved')->sole());
    expect($approved)->user_name->toBe('Approver')->subject_label->toBe('PR-00001 (March 2026)');

    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.audit.view'], user: $this->platformUser(['name' => 'Auditor']), features: ['finance.payroll']);
    $this->get($this->workspaceUrl('acme', 'payroll/audit?subject=run'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('payroll/audit/index')->has('events.data', 3)->where('events.data.0.action', 'run.paid'));

    $this->actingAsMember('acme', ['finance.payroll.pay.view'], user: $this->approver, features: ['finance.payroll']);
    $this->get($this->workspaceUrl('acme', 'payroll/audit'))->assertForbidden();
});

it('refuses to change or delete the audit trail in the database itself', function () {
    payrollEmployee('Akol');

    expect(fn () => DB::table('payroll_audit_events')->update(['action' => 'x']))->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::table('payroll_audit_events')->delete())->toThrow(QueryException::class, 'append-only');
})->skip(fn () => DB::getDriverName() !== 'pgsql', 'PostgreSQL only');

it('adds one-off adjustments to a draft, recalculating it and making the editor its preparer', function () {
    $akol = payrollEmployee('Akol', salary: '1000');
    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
    $run = lifecycleRun();
    $before = $this->asTenant('acme', fn () => Payslip::query()->sole());

    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/adjustments"), ['employee_id' => $akol->id, 'kind' => 'earning', 'name' => 'Eid bonus', 'amount' => '250.50', 'taxable' => '0'])->assertSessionHasNoErrors();
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/adjustments"), ['employee_id' => $akol->id, 'kind' => 'deduction', 'name' => 'Advance recovered', 'amount' => '100', 'taxable' => '1'])->assertSessionHasNoErrors();

    $after = $this->asTenant('acme', fn () => Payslip::query()->sole());
    expect($after->earnings_minor)->toBe($before->earnings_minor + 25_050)
        // Untaxed bonus: tax unchanged; the deduction comes straight off.
        ->and($after->income_tax_minor)->toBe($before->income_tax_minor)
        ->and($after->net_minor)->toBe($before->net_minor + 25_050 - 10_000)
        ->and(array_column($after->lines, 'name'))->toContain('Eid bonus', 'Advance recovered');

    // Someone else adding one becomes the preparer: they cannot approve their own change.
    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.prepare', 'finance.payroll.runs.approve'], user: $this->approver, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/adjustments"), ['employee_id' => $akol->id, 'kind' => 'earning', 'name' => 'Arrears', 'amount' => '10', 'taxable' => '1'])->assertSessionHasNoErrors();
    expect(lifecycleRun()->prepared_by)->toBe($this->approver->id);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertSessionHasErrors('run');

    $arrears = $this->asTenant('acme', fn () => RunAdjustment::query()->where('name', 'Arrears')->sole());
    $this->delete($this->workspaceUrl('acme', "payroll/runs/{$run->id}/adjustments/{$arrears->id}"))->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => expect(RunAdjustment::query()->count())->toBe(2));

    // Approved: no more adjustments.
    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve'], user: $this->reviewer, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertSessionHasNoErrors();
    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    $this->post($this->workspaceUrl('acme', "payroll/runs/{$run->id}/adjustments"), ['employee_id' => $akol->id, 'kind' => 'earning', 'name' => 'Late', 'amount' => '10'])->assertSessionHasErrors('run');

    $actions = $this->asTenant('acme', fn () => PayrollAuditEvent::query()->where('subject_type', 'run')->pluck('action')->all());
    expect(array_count_values($actions))->toMatchArray(['run.adjustment_added' => 3, 'run.adjustment_removed' => 1]);
});

it('charges pay to the project a person is allocated to, and leaves the rest untagged', function () {
    $akol = payrollEmployee('Akol');
    payrollEmployee('Nyandeng', salary: '50000');
    $project = $this->asTenant('acme', fn () => DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'CLN', 'name' => 'Clinic', 'active' => true]));
    $this->asTenant('acme', fn () => Workspace::current()->forceFill(['dimensions' => [DimensionValue::PROJECT]])->save());

    $this->put($this->workspaceUrl('acme', "payroll/employees/{$akol->id}/allocation"), ['project_id' => $project->id])->assertSessionHasNoErrors();
    $this->put($this->workspaceUrl('acme', "payroll/employees/{$akol->id}/allocation"), ['project_id' => (string) Str::uuid()])->assertSessionHasErrors('project_id');

    $run = preparedAndApproved();
    $journal = $this->asTenant('acme', fn () => Journal::query()->where('source_type', 'finance.payroll.posted')->sole());
    $slip = $this->asTenant('acme', fn () => Payslip::query()->where('employee_id', $akol->id)->sole());
    $lines = $this->asTenant('acme', fn () => JournalLine::query()->where('journal_id', $journal->id)->where('debit_minor', '>', 0)->get());

    expect($lines->where('project_id', $project->id)->sum('debit_minor'))->toBe($slip->earnings_minor + $slip->social_security_employer_minor)
        ->and($lines->sum('debit_minor'))->toBe($run->earnings_minor + $run->social_security_employer_minor)
        ->and($lines->whereNull('project_id')->sum('debit_minor'))->toBeGreaterThan(0);
});
