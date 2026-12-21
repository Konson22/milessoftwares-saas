<?php

use App\Finance\Grants;
use App\Finance\Payroll\Allocations;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\Grant;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\PayrollAuditEvent;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipAllocation;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
| Percentage split of staff costs (RFQ 5.9.10): a person's allocation is lines
| with shares totalling 100%; the payroll journal splits gross pay and employer
| contributions by them, to the minor unit, and a run is refused when the shares
| do not total 100%.
*/

beforeEach(function () {
    $this->travelTo('2026-03-20 09:00');
    $this->officer = $this->platformUser(['name' => 'Officer']);
    $this->approver = $this->platformUser(['name' => 'Approver']);
    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    payrollSetUpRules();
    $this->asTenant('acme', fn () => Workspace::current()->forceFill(['dimensions' => [DimensionValue::PROJECT, DimensionValue::GRANT]])->save());
    $this->centre = $this->asTenant('acme', fn () => DimensionValue::query()->create(['kind' => DimensionValue::COST_CENTRE, 'code' => 'JUBA', 'name' => 'Juba HQ', 'active' => true]));
    $this->project = $this->asTenant('acme', fn () => DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'CLN', 'name' => 'Clinic', 'active' => true]));
    $this->grant = $this->asTenant('acme', fn () => DimensionValue::query()->create(['kind' => DimensionValue::GRANT, 'code' => 'EU-1', 'name' => 'EU grant', 'active' => true]));
});

function allocUrl($employee): string
{
    return test()->workspaceUrl('acme', "payroll/employees/{$employee->id}/allocation");
}

function allocSplit($employee, array $lines, ?string $from = null)
{
    return test()->put(allocUrl($employee), ['lines' => $lines, ...($from === null ? [] : ['effective_from' => $from])]);
}

function allocApprovedRun(): PayrollRun
{
    test()->actingAsMember('acme', PAYROLL_ALL, user: test()->officer, features: ['finance.payroll']);
    test()->post(test()->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
    $run = test()->asTenant('acme', fn () => PayrollRun::query()->sole());
    test()->actingAsMember('acme', ['finance.payroll.pay.view', 'finance.payroll.runs.approve'], user: test()->approver, features: ['finance.payroll']);
    test()->post(test()->workspaceUrl('acme', "payroll/runs/{$run->id}/approve"))->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => $run->refresh());
}

it('divides shares to the minor unit so the parts always add up', function () {
    expect(Allocations::split(100, [3333, 3333, 3334]))->toBe([33, 33, 34])
        ->and(array_sum(Allocations::split(100001, [3333, 3333, 3334])))->toBe(100001)
        ->and(Allocations::split(1, [5000, 5000]))->toBe([1, 0])
        ->and(Allocations::split(0, [6000, 4000]))->toBe([0, 0]);
});

it('splits gross pay and employer contributions by the allocation and posts one balanced journal', function () {
    $akol = payrollEmployee('Akol');
    payrollEmployee('Nyandeng', salary: '50000');
    allocSplit($akol, [
        ['project_id' => $this->project->id, 'cost_centre_id' => $this->centre->id, 'percent' => '60'],
        ['grant_id' => $this->grant->id, 'cost_centre_id' => $this->centre->id, 'percent' => '40'],
    ])->assertSessionHasNoErrors();

    $run = allocApprovedRun();
    $slip = $this->asTenant('acme', fn () => Payslip::query()->where('employee_id', $akol->id)->sole());
    $journal = $this->asTenant('acme', fn () => Journal::query()->where('source_type', 'finance.payroll.posted')->sole());
    $lines = $this->asTenant('acme', fn () => JournalLine::query()->where('journal_id', $journal->id)->get());
    $cost = $slip->earnings_minor + $slip->social_security_employer_minor;
    $project = $lines->where('project_id', $this->project->id)->sum('debit_minor');
    $grant = $lines->where('grant_id', $this->grant->id)->sum('debit_minor');

    expect($project + $grant)->toBe($cost)
        ->and($project)->toBe((int) round($cost * 0.6))
        ->and($lines->sum('debit_minor'))->toBe($lines->sum('credit_minor'))
        ->and($lines->sum('debit_minor'))->toBe($run->earnings_minor + $run->social_security_employer_minor)
        ->and($lines->where('credit_minor', '>', 0)->whereNotNull('grant_id')->count())->toBe(0)
        ->and($this->asTenant('acme', fn () => PayslipAllocation::query()->where('payroll_payslip_id', $slip->id)->pluck('percent_bp')->sort()->values()->all()))->toBe([4000, 6000]);

    // The journal names nobody.
    expect($journal->memo)->not->toContain('Akol');
});

it('keeps what a past run cost when the allocation changes later', function () {
    $akol = payrollEmployee('Akol');
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '100']])->assertSessionHasNoErrors();
    $run = allocApprovedRun();
    $before = $this->asTenant('acme', fn () => JournalLine::query()->where('project_id', $this->project->id)->sum('debit_minor'));

    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    allocSplit($akol, [['grant_id' => $this->grant->id, 'percent' => '100']], '2026-03-21')->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => JournalLine::query()->where('project_id', $this->project->id)->sum('debit_minor')))->toBe($before)
        ->and($this->asTenant('acme', fn () => PayslipAllocation::query()->where('project_id', $this->project->id)->count()))->toBe(1)
        ->and($run->status)->toBe(PayrollRun::APPROVED);
});

it('refuses shares that do not total 100%, repeat a charge or charge nothing', function () {
    $akol = payrollEmployee('Akol');

    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '60'], ['grant_id' => $this->grant->id, 'percent' => '30']])->assertSessionHasErrors('lines');
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '50'], ['project_id' => $this->project->id, 'percent' => '50']])->assertSessionHasErrors('lines');
    allocSplit($akol, [['percent' => '100']])->assertSessionHasErrors('lines');
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '100.005']])->assertSessionHasErrors('lines');

    expect($this->asTenant('acme', fn () => DB::table('payroll_allocations')->count()))->toBe(0);
});

it('refuses to prepare a run for someone whose shares do not total 100%', function () {
    $akol = payrollEmployee('Akol');
    // Stored wrongly behind the application's back.
    DB::table('payroll_allocations')->insert([
        'id' => (string) Str::uuid(), 'organization_id' => $akol->organization_id, 'employee_id' => $akol->id, 'project_id' => $this->project->id,
        'percent_bp' => 7000, 'effective_from' => '2025-01-01', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasErrors('run');

    expect($this->asTenant('acme', fn () => PayrollRun::query()->count()))->toBe(0);
});

it('leaves people without an allocation untagged, as before', function () {
    payrollEmployee('Nyandeng');
    allocApprovedRun();

    $lines = $this->asTenant('acme', fn () => JournalLine::query()->where('debit_minor', '>', 0)->get());
    expect($lines->whereNotNull('project_id')->count())->toBe(0)->and($lines->sum('debit_minor'))->toBeGreaterThan(0);
});

it('lets only those who manage people change an allocation, and audits it', function () {
    $akol = payrollEmployee('Akol');

    $this->actingAsMember('acme', ['finance.payroll.employees.view'], user: $this->platformUser(['name' => 'Viewer']), features: ['finance.payroll']);
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '100']])->assertForbidden();

    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '100']])->assertSessionHasNoErrors();
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '70'], ['grant_id' => $this->grant->id, 'percent' => '30']], '2026-04-01')->assertSessionHasNoErrors();

    $events = $this->asTenant('acme', fn () => PayrollAuditEvent::query()->where('action', 'employee.allocated')->orderBy('created_at')->get());
    expect($events)->toHaveCount(2)
        ->and($events[1]->details['after'])->toHaveCount(2)
        ->and($events[1]->details['before'])->toHaveCount(1)
        ->and($events[1]->user_id)->toBe($this->officer->id);

    // The first set ended the day before the second began.
    expect($this->asTenant('acme', fn () => DB::table('payroll_allocations')->where('project_id', $this->project->id)->orderBy('effective_from')->pluck('effective_to')->first()))->toStartWith('2026-03-31');
});

it('still accepts the single allocation the page used to send', function () {
    $akol = payrollEmployee('Akol');

    $this->put(allocUrl($akol), ['project_id' => $this->project->id])->assertSessionHasNoErrors();
    $this->put(allocUrl($akol), ['project_id' => (string) Str::uuid()])->assertSessionHasErrors('project_id');

    expect($this->asTenant('acme', fn () => DB::table('payroll_allocations')->where('employee_id', $akol->id)->value('percent_bp')))->toBe(10000);
});

it('carries the single allocation people had into one line at 100% when migrated, and rolls back cleanly', function () {
    $akol = payrollEmployee('Akol');
    DB::table('payroll_employees')->where('id', $akol->id)->update(['project_id' => $this->project->id, 'cost_centre_id' => $this->centre->id]);
    payrollEmployee('Nyandeng');
    $migration = require base_path('database/migrations/2026_12_21_100000_create_payroll_allocations.php');

    $migration->down();
    expect(Schema::hasTable('payroll_allocations'))->toBeFalse();
    $migration->up();

    $rows = DB::table('payroll_allocations')->get();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->employee_id)->toBe($akol->id)
        ->and($rows[0]->project_id)->toBe($this->project->id)
        ->and($rows[0]->percent_bp)->toBe(10000);
});

it('refuses a run while someone has no allocation when the organization requires everyone to have one', function () {
    $akol = payrollEmployee('Akol');
    payrollEmployee('Nyandeng');
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '100']])->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => Workspace::current()->forceFill(['payroll_require_allocation' => true])->save());

    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])
        ->assertSessionHasErrors('run');
    expect(session('errors')->first('run'))->toContain('Nyandeng');
    expect($this->asTenant('acme', fn () => PayrollRun::query()->count()))->toBe(0);

    $this->asTenant('acme', fn () => Workspace::current()->forceFill(['payroll_require_allocation' => false])->save());
    $this->post($this->workspaceUrl('acme', 'payroll/runs'), ['month' => '2026-03', 'pay_date' => '2026-03-28'])->assertSessionHasNoErrors();
});

it('shows the staff cost of a grant in its donor report, by the share allocated to it', function () {
    $donor = $this->asTenant('acme', fn () => Donor::query()->create(['name' => 'EU']));
    $this->asTenant('acme', fn () => app(Grants::class)->create($donor, 'EU-9', 'Health', 100000000, null, null, 'on_spending', User::query()->firstOrFail()));
    $grantDimension = $this->asTenant('acme', fn () => DimensionValue::query()->where('code', 'EU-9')->sole());
    $akol = payrollEmployee('Akol');
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '60'], ['grant_id' => $grantDimension->id, 'percent' => '40']])->assertSessionHasNoErrors();

    allocApprovedRun();
    $slip = $this->asTenant('acme', fn () => Payslip::query()->sole());
    $this->actingAsMember('acme', PAYROLL_ALL, user: $this->officer, features: ['finance.payroll']);
    $grant = $this->asTenant('acme', fn () => Grant::query()->sole());
    $report = $this->asTenant('acme', fn () => app(Grants::class)->donorReport($grant, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31')));

    $row = collect($report['rows'])->firstWhere('code', '6100');
    $employer = collect($report['rows'])->firstWhere('code', '6110');
    expect($row['periodMinor'])->toBe((int) round($slip->earnings_minor * 0.4))
        ->and(($employer['periodMinor'] ?? 0) + $row['periodMinor'])->toBe((int) round($slip->earnings_minor * 0.4) + (int) round($slip->social_security_employer_minor * 0.4));
});

it('refuses to change what an approved run was split by in the database itself', function () {
    $akol = payrollEmployee('Akol');
    allocSplit($akol, [['project_id' => $this->project->id, 'percent' => '100']])->assertSessionHasNoErrors();
    allocApprovedRun();

    expect(fn () => DB::table('payroll_payslip_allocations')->update(['percent_bp' => 1]))->toThrow(QueryException::class, 'never change');
})->skip(fn () => DB::getDriverName() !== 'pgsql', 'PostgreSQL only');
