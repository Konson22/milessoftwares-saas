<?php

use App\Finance\Advances;
use App\Mail\AdvanceReminder;
use App\Models\Account;
use App\Models\AdvanceSettlement;
use App\Models\AuditEvent;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\Journal;
use App\Models\PayrollRun;
use App\Models\StaffAdvance;
use App\Models\StaffMember;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 7 staff advances (App\Finance\Advances): advances paid to a member
| of staff open a register entry, are accounted for (expenses and cash
| returned) or written off with someone else's approval, and age past the
| date they are due.
*/

const ADV_PREPARER = ['finance.payments.view', 'finance.payments.prepare', 'finance.payments.disburse'];
const ADV_APPROVER = ['finance.payments.view', 'finance.payments.approve'];

function advUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function advAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

function advAs(array $permissions, string $name): void
{
    test()->people[$name] ??= test()->platformUser(['name' => $name, 'email' => strtolower($name).'@acme.test']);
    test()->actingAsMember('acme', $permissions, user: test()->people[$name]);
}

function advStaff(string $name): StaffMember
{
    advAs(ADV_PREPARER, 'Preparer');
    test()->post(advUrl('staff-members'), ['name' => $name])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => StaffMember::query()->where('name', $name)->sole());
}

/** Raises and pays an advance; returns the request's or the disbursement's response. */
function advPay(StaffMember $staff, string $amount, string $payOn, string $dueOn)
{
    advAs(ADV_PREPARER, 'Preparer');

    return test()->payThroughRequest(['kind' => 'advance', 'account_id' => advAccount('1010'), 'amount' => $amount, 'pay_on' => $payOn, 'description' => 'Field trip', 'staff_member_id' => $staff->id, 'liquidate_by' => $dueOn]);
}

function advBalance(string $code): int
{
    return test()->asTenant('acme', function () use ($code) {
        $account = Account::query()->where('code', $code)->sole();

        return (int) $account->lines()->sum('debit_minor') - (int) $account->lines()->sum('credit_minor');
    });
}

function advSettlement(int $totalMinor): AdvanceSettlement
{
    return test()->asTenant('acme', fn () => AdvanceSettlement::query()->where('total_minor', $totalMinor)->sole());
}

beforeEach(function () {
    $this->people = new ArrayObject;
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->travelTo('2026-10-20 09:00');
});

it('opens an advance when it is paid, and settles it with expenses and cash returned once someone else approves', function () {
    $amina = advStaff('Amina');
    advAs(ADV_PREPARER, 'Preparer');
    $this->post(advUrl('payment-requests'), ['kind' => 'advance', 'account_id' => advAccount('1010'), 'amount' => '100', 'pay_on' => '2026-10-01', 'description' => 'Trip'])
        ->assertSessionHasErrors(['staff_member_id', 'liquidate_by']);
    advPay($amina, '100', '2026-10-01', '2026-10-15')->assertSessionHasNoErrors();

    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());
    expect($advance->amount_minor)->toBe(100_00)->and($advance->due_on->toDateString())->toBe('2026-10-15')
        ->and(advBalance('1250'))->toBe(100_00);

    // Overdue (due 15 Oct, today 20 Oct): no new advance until it is settled.
    advPay($amina, '50', '2026-10-20', '2026-10-30')->assertSessionHasErrors('staff_member_id');

    // More than is outstanding is refused.
    $account = fn (array $lines, string $refund = '') => $this->post(advUrl("advances/{$advance->id}/settlements"), [
        'settled_on' => '2026-10-18', 'lines' => $lines, 'refund' => $refund, 'refund_account_id' => advAccount('1010'),
    ]);
    $account([['account_id' => advAccount('6900'), 'description' => 'Fuel', 'amount' => '90']], '20')->assertSessionHasErrors('lines');
    $account([['account_id' => advAccount('6900'), 'description' => 'Fuel', 'amount' => '70']], '30')->assertSessionHasNoErrors();
    $settlement = advSettlement(100_00);
    // Nothing is left while that waits.
    $account([], '1')->assertSessionHasErrors('lines');
    expect(advBalance('1250'))->toBe(100_00);

    $this->post(advUrl("advance-settlements/{$settlement->id}/approve"))->assertForbidden(); // a preparer

    advAs(ADV_APPROVER, 'Approver');
    $this->post(advUrl("advance-settlements/{$settlement->id}/approve"))->assertSessionHasNoErrors();

    $advance->refresh();
    expect($this->asTenant('acme', fn () => $advance->fresh()->status))->toBe(StaffAdvance::SETTLED)
        ->and(advBalance('1250'))->toBe(0)
        ->and(advBalance('6900'))->toBe(70_00)
        ->and(advBalance('1010'))->toBe(-70_00)
        ->and($this->asTenant('acme', fn () => Journal::query()->where('source_type', Journal::ADVANCE_SETTLEMENT)->count()))->toBe(1);

    // Settled: a new advance goes ahead.
    advPay($amina, '50', '2026-10-20', '2026-10-30')->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => AuditEvent::query()->whereIn('action', ['staff_advance.opened', 'advance_settlement.expenses_submitted', 'advance_settlement.expenses_approved'])->count()))->toBe(4);
});

it('writes off what cannot be recovered, rejects settlements with a reason, and ages what is open', function () {
    $amina = advStaff('Amina');
    $ben = advStaff('Ben');
    advPay($amina, '100', '2026-06-01', '2026-06-30')->assertSessionHasNoErrors(); // 112 days overdue
    advPay($ben, '40', '2026-10-10', '2026-10-31')->assertSessionHasNoErrors(); // not due
    $old = $this->asTenant('acme', fn () => StaffAdvance::query()->where('staff_member_id', $amina->id)->sole());

    advAs(ADV_PREPARER, 'Preparer');
    $this->post(advUrl("advances/{$old->id}/write-off"), ['settled_on' => '2026-10-20', 'amount' => '30'])->assertSessionHasErrors('note');
    $this->post(advUrl("advances/{$old->id}/write-off"), ['settled_on' => '2026-10-20', 'amount' => '30', 'note' => 'Left the organization'])->assertSessionHasNoErrors();
    $writeOff = advSettlement(30_00);
    // Someone who may approve still does not decide their own.
    advAs([...ADV_APPROVER, ...ADV_PREPARER], 'Both');
    $this->post(advUrl("advances/{$old->id}/write-off"), ['settled_on' => '2026-10-20', 'amount' => '10', 'note' => 'Again'])->assertSessionHasNoErrors();
    $again = advSettlement(10_00);
    $this->post(advUrl("advance-settlements/{$again->id}/approve"))->assertSessionHasErrors('settlement');

    advAs(ADV_APPROVER, 'Approver');
    $this->post(advUrl("advance-settlements/{$again->id}/reject"), [])->assertSessionHasErrors('note');
    $this->post(advUrl("advance-settlements/{$again->id}/reject"), ['note' => 'Duplicate'])->assertSessionHasNoErrors();
    $this->post(advUrl("advance-settlements/{$writeOff->id}/approve"))->assertSessionHasNoErrors();
    $this->post(advUrl("advance-settlements/{$writeOff->id}/approve"))->assertSessionHasErrors('settlement'); // decided

    expect(advBalance('6850'))->toBe(30_00)->and(advBalance('1250'))->toBe(110_00);

    $this->get(advUrl('advances'))->assertInertia(fn (Assert $page) => $page
        ->component('advances/index')
        ->where('buckets.d90_plus', 70_00)
        ->where('buckets.not_due', 40_00)
        ->where('registerMinor', 110_00)
        ->where('ledgerMinor', 110_00)
        ->where('rows.0.daysOverdue', 112)
        ->has('pending', 0));
    $this->get(advUrl('advances?export=1'))->assertOk()->assertDownload('staff-advances-2026-10-20.xlsx');
    $this->get(advUrl("advances/{$old->id}"))->assertInertia(fn (Assert $page) => $page->has('settlements', 2)->where('advance.outstandingMinor', 70_00));
});

it('runs budget control on the expenses when a settlement is approved', function () {
    $this->actingAsMember('acme', ['finance.periods.manage', 'finance.journals.view'], user: $this->platformUser(['name' => 'Closer', 'email' => 'closer@acme.test']));
    $this->post(advUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12])->assertSessionHasNoErrors();
    $this->asTenant('acme', function () {
        $budget = Budget::query()->create(['fiscal_year_id' => FiscalYear::query()->sole()->id, 'name' => 'Plan']);
        BudgetLine::query()->create(['budget_id' => $budget->id, 'account_id' => Account::query()->where('code', '6900')->sole()->id, 'period' => 10, 'amount_minor' => 50_00]);
    });
    $this->actingAsMember('acme', ['finance.approvals.configure', 'finance.approvals.view'], user: $this->platformUser(['name' => 'Admin', 'email' => 'admin@acme.test']));
    $this->put(advUrl('budgets/control'), ['budget_control' => '1'])->assertSessionHasNoErrors();

    advPay(advStaff('Amina'), '100', '2026-10-05', '2026-10-30')->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());
    $this->post(advUrl("advances/{$advance->id}/settlements"), ['settled_on' => '2026-10-18', 'lines' => [['account_id' => advAccount('6900'), 'description' => 'Fuel', 'amount' => '80']]])->assertSessionHasNoErrors();

    advAs(ADV_APPROVER, 'Approver');
    $this->post(advUrl('advance-settlements/'.advSettlement(80_00)->id.'/approve'))->assertSessionHasErrors('budget_override');
    expect(advBalance('1250'))->toBe(100_00);
});

it('mails staff about overdue advances once a week, never twice the same day, and not when nothing is overdue or unsettled', function () {
    Mail::fake();
    $amina = advStaff('Amina');
    $ben = advStaff('Ben');
    $this->asTenant('acme', fn () => $amina->forceFill(['email' => 'amina@example.org'])->save());
    advPay($amina, '100', '2026-06-01', '2026-06-30')->assertSessionHasNoErrors(); // overdue
    advPay($ben, '40', '2026-10-10', '2026-10-31')->assertSessionHasNoErrors();    // not due, and no email

    $run = fn () => $this->asTenant('acme', fn () => app(Advances::class)->remindOverdue(CarbonImmutable::today(), 'Acme'));

    expect($run())->toBe(1)->and($run())->toBe(0);
    Mail::assertSent(AdvanceReminder::class, fn ($mail) => $mail->hasTo('amina@example.org') && str_contains($mail->render(), '100'));
    Mail::assertSent(AdvanceReminder::class, 1);

    $this->travel(6)->days();
    expect($run())->toBe(0);
    $this->travel(1)->days();
    expect($run())->toBe(1)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'staff_advance.reminded')->count()))->toBe(2);
});

it('recovers an advance from pay when the payroll is approved, and gives it back when the payroll is reversed', function () {
    $officer = $this->platformUser(['name' => 'Officer', 'email' => 'officer@acme.test']);
    $approver = $this->platformUser(['name' => 'Approver', 'email' => 'approver@acme.test']);
    $this->actingAsMember('acme', PAYROLL_ALL, user: $officer, features: ['finance.payroll']);
    payrollSetUpRules();
    $akol = payrollEmployee('Akol');
    $other = payrollEmployee('Nyandeng');

    advAs(ADV_PREPARER, 'Preparer');
    $this->post(advUrl('staff-members'), ['name' => 'Akol Deng', 'payroll_reference' => $akol->employee_number])->assertSessionHasNoErrors();
    $staff = $this->asTenant('acme', fn () => StaffMember::query()->where('name', 'Akol Deng')->sole());
    advPay($staff, '100', '2026-10-01', '2026-10-30')->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());

    $this->actingAsMember('acme', PAYROLL_ALL, user: $officer, features: ['finance.payroll']);
    $this->post(advUrl('payroll/runs'), ['month' => '2026-10', 'pay_date' => '2026-10-28'])->assertSessionHasNoErrors();
    $run = $this->asTenant('acme', fn () => PayrollRun::query()->sole());
    $recover = fn (string $employee, string $amount) => $this->post(advUrl("payroll/runs/{$run->id}/advance-recoveries"), ['employee_id' => $employee, 'staff_advance_id' => $advance->id, 'amount' => $amount]);

    $recover($other->id, '10')->assertSessionHasErrors('staff_advance_id'); // not theirs
    $recover($akol->id, '100.01')->assertSessionHasErrors('amount'); // more than is owed
    $recover($akol->id, '40')->assertSessionHasNoErrors();
    $recover($akol->id, '61')->assertSessionHasErrors('amount'); // 60 left, counting the 40 already planned

    $this->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve'], user: $approver, features: ['finance.payroll']);
    $this->post(advUrl("payroll/runs/{$run->id}/approve"))->assertSessionHasNoErrors();

    $advance = $this->asTenant('acme', fn () => $advance->fresh());
    $journal = $this->asTenant('acme', fn () => Journal::query()->where('source_type', 'finance.payroll.posted')->sole());
    $credit = $this->asTenant('acme', fn () => (int) $journal->lines()->whereHas('account', fn ($query) => $query->where('system_key', Account::EMPLOYEE_ADVANCES))->sum('credit_minor'));
    expect($advance->settled_minor)->toBe(40_00)->and($advance->status)->toBe(StaffAdvance::OPEN)->and($credit)->toBe(40_00)
        ->and($this->asTenant('acme', fn () => AdvanceSettlement::query()->where('kind', AdvanceSettlement::PAYROLL)->sole()->journal_id))->toBe($journal->id);

    $this->post(advUrl("payroll/runs/{$run->id}/reverse"), ['reason' => 'Wrong month'])->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => $advance->fresh());
    expect($advance->settled_minor)->toBe(0)->and($advance->status)->toBe(StaffAdvance::OPEN)
        ->and($this->asTenant('acme', fn () => AdvanceSettlement::query()->sole()->status))->toBe(AdvanceSettlement::REVERSED);
});

it('reports outstanding advances by the field office and project they were requested for', function () {
    $amina = advStaff('Amina');
    [$office, $project] = $this->asTenant('acme', fn () => [
        DimensionValue::query()->create(['kind' => DimensionValue::COST_CENTRE, 'code' => 'JUB', 'name' => 'Juba office']),
        DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'P1', 'name' => 'Water']),
    ]);
    advAs(ADV_PREPARER, 'Preparer');
    $this->payThroughRequest(['kind' => 'advance', 'account_id' => advAccount('1010'), 'amount' => '100', 'pay_on' => '2026-10-01', 'description' => 'Trip', 'staff_member_id' => $amina->id, 'liquidate_by' => '2026-11-15', 'cost_centre_id' => $office->id, 'project_id' => $project->id])->assertSessionHasNoErrors();
    advPay($amina, '40', '2026-10-02', '2026-11-15')->assertSessionHasNoErrors();

    advAs(['finance.payments.view'], 'Viewer');
    $this->get(advUrl('advances'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('byCostCentre', ['JUB · Juba office' => 100_00, 'None' => 40_00])
        ->where('byProject', ['P1 · Water' => 100_00, 'None' => 40_00])
        ->where('rows.0.costCentre', 'JUB · Juba office'));
});

it('carries documents on an advance, for those who prepare payments and see them', function () {
    Storage::fake('local');
    $amina = advStaff('Amina');
    advPay($amina, '100', '2026-10-01', '2026-11-15')->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());

    advAs(ADV_PREPARER, 'Preparer');
    $this->post(advUrl("advances/{$advance->id}/attachments"), ['file' => UploadedFile::fake()->create('trip-approval.pdf', 20, 'application/pdf'), 'document_type' => 'approval'])->assertSessionHasNoErrors();
    $this->get(advUrl("advances/{$advance->id}"))->assertInertia(fn (Assert $page) => $page->where('canAttach', true)->has('attachments', 1)->where('attachments.0.type', 'Approval'));

    advAs(ADV_APPROVER, 'Approver');
    $this->post(advUrl("advances/{$advance->id}/attachments"), ['file' => UploadedFile::fake()->create('x.pdf', 20, 'application/pdf')])->assertForbidden();
});
