<?php

use App\Models\Attendant;
use App\Models\CashMovement;
use App\Models\StaffAdvance;
use App\Models\StaffAttendance;
use App\Models\StaffPayment;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Station staff: attendance, advances and pay. Pay leaves the drawer only
| when someone other than the recorder (and not the person paid) approves.
*/

beforeEach(fn () => petrolWorkspace());

/** @return list<string> */
it('keeps one attendance mark per person per day and counts pump days', function () {
    $yard = forecourt();
    asCashier();

    $this->post(at('staff/attendance'), ['date' => '2026-11-08', 'entries' => [['attendant_id' => $yard['attendant'], 'status' => 'late', 'note' => 'Bus']]])->assertSessionHasNoErrors();
    $this->post(at('staff/attendance'), ['date' => '2026-11-08', 'entries' => [['attendant_id' => $yard['attendant'], 'status' => 'present']]])->assertSessionHasNoErrors();
    $this->post(at('staff/attendance'), ['date' => '2026-11-09', 'entries' => [['attendant_id' => $yard['attendant'], 'status' => 'present']]])->assertSessionHasErrors('date');

    expect($this->asTenant('acme', fn () => StaffAttendance::query()->count()))->toBe(1)
        ->and($this->asTenant('acme', fn () => StaffAttendance::query()->sole()->status))->toBe('present');

    $this->get(at('staff/attendance?date=2026-11-08'))->assertInertia(fn (Assert $page) => $page
        ->component('staff/attendance')
        ->where('people.0.status', 'present')
        ->where('people.0.onPump', true)
        ->where('month.rows.0.present', 1)
        ->where('month.rows.0.pumpDays', 1));
});

it('pays an advance from the drawer only after someone else approves, never to themselves', function () {
    $yard = forecourt();
    $manager = auth()->user();
    $amina = $this->platformUser(['name' => 'Amina']);
    $this->asTenant('acme', fn () => Attendant::query()->whereKey($yard['attendant'])->update(['user_id' => $amina->id]));

    $cashier = asCashier();
    $this->post(at('staff/advances'), ['attendant_id' => $yard['attendant'], 'amount' => '50.00', 'currency' => 'SSP', 'paid_from' => 'drawer', 'reason' => 'School fees'])->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());
    $drawer = drawerNow($yard['shift']);

    // The cashier has no approval permission; Amina may not approve her own.
    $this->post(at("staff/advances/{$advance->id}/approve"))->assertForbidden();
    $this->actingAsMember('acme', ['petrol.staff.approve', 'petrol.staff.view'], user: $amina, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at("staff/advances/{$advance->id}/approve"))->assertSessionHasErrors('decision');

    $events = count(financeEvents());
    manager($manager);
    $this->post(at("staff/advances/{$advance->id}/approve"))->assertSessionHasNoErrors();
    $this->post(at("staff/advances/{$advance->id}/approve"))->assertSessionHasNoErrors();

    expect(drawerNow($yard['shift']))->toBe($drawer - 5000)
        ->and($this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::STAFF_ADVANCE)->count()))->toBe(1)
        ->and(financeEvents())->toHaveCount($events + 1);
});

it('works out daily pay from attendance, recovers the advance, and pays the net', function () {
    $yard = forecourt();
    $manager = auth()->user();
    $this->post(at("staff/{$yard['attendant']}/terms"), ['position' => 'attendant', 'pay_basis' => 'daily', 'pay_rate' => '20.00', 'pay_currency' => 'SSP'])->assertSessionHasNoErrors();

    $cashier = asCashier();
    foreach (['2026-11-05', '2026-11-06', '2026-11-07'] as $day) {
        $this->post(at('staff/attendance'), ['date' => $day, 'entries' => [['attendant_id' => $yard['attendant'], 'status' => 'present']]])->assertSessionHasNoErrors();
    }
    $this->post(at('staff/attendance'), ['date' => '2026-11-08', 'entries' => [['attendant_id' => $yard['attendant'], 'status' => 'absent']]])->assertSessionHasNoErrors();
    $this->post(at('staff/advances'), ['attendant_id' => $yard['attendant'], 'amount' => '50.00', 'currency' => 'SSP', 'paid_from' => 'drawer', 'reason' => 'Rent'])->assertSessionHasNoErrors();
    manager($manager);
    $this->post(at('staff/advances/'.$this->asTenant('acme', fn () => StaffAdvance::query()->sole()->id).'/approve'))->assertSessionHasNoErrors();

    asCashier($cashier);
    $this->post(at('staff/payments'), ['attendant_id' => $yard['attendant'], 'period_from' => '2026-11-01', 'period_to' => '2026-11-08', 'paid_from' => 'drawer'])->assertSessionHasNoErrors();
    $pay = $this->asTenant('acme', fn () => StaffPayment::query()->sole());
    expect($pay->days_present)->toBe(3)
        ->and($pay->gross_minor)->toBe(6000)
        ->and($pay->advance_minor)->toBe(5000)
        ->and($pay->net_minor)->toBe(1000);

    // The same days cannot be paid twice.
    $this->post(at('staff/payments'), ['attendant_id' => $yard['attendant'], 'period_from' => '2026-11-08', 'period_to' => '2026-11-08', 'paid_from' => 'drawer'])->assertSessionHasErrors('period_from');

    $drawer = drawerNow($yard['shift']);
    manager($manager);
    $this->post(at("staff/payments/{$pay->id}/approve"))->assertSessionHasNoErrors();

    expect(drawerNow($yard['shift']))->toBe($drawer - 1000)
        ->and($this->asTenant('acme', fn () => StaffAdvance::query()->sole()->recovered_minor))->toBe(5000)
        ->and($this->asTenant('acme', fn () => StaffPayment::query()->sole()->status))->toBe(StaffPayment::APPROVED);

    $this->get(at('staff/pay'))->assertInertia(fn (Assert $page) => $page
        ->component('staff/pay')
        ->where('people.0.owed', [])
        ->where('payments.0.netMinor', 1000));
});

it('refuses to pay more from the drawer than it holds, and refuses the recorder approving', function () {
    $yard = forecourt();
    $this->post(at('staff/advances'), ['attendant_id' => $yard['attendant'], 'amount' => '5000.00', 'currency' => 'SSP', 'paid_from' => 'drawer', 'reason' => 'Big'])->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());

    $this->post(at("staff/advances/{$advance->id}/approve"))->assertSessionHasErrors('decision');
    manager();
    $this->post(at("staff/advances/{$advance->id}/approve"))->assertSessionHasErrors('paid_from');

    expect($this->asTenant('acme', fn () => StaffAdvance::query()->sole()->status))->toBe(StaffAdvance::PENDING)
        ->and($this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::STAFF_ADVANCE)->count()))->toBe(0);
});

it('reports what the station spent per currency and leaves refused claims and advances out of profit', function () {
    $yard = forecourt();
    $this->post(at('expenses'), ['category_id' => expenseCategory(), 'description' => 'Generator diesel', 'amount' => '30.00', 'paid_from' => 'cash'])->assertSessionHasNoErrors();
    $this->post(at('staff/advances'), ['attendant_id' => $yard['attendant'], 'amount' => '10.00', 'currency' => 'SSP', 'paid_from' => 'bank', 'reason' => 'Fees'])->assertSessionHasNoErrors();
    $advance = $this->asTenant('acme', fn () => StaffAdvance::query()->sole());
    manager();
    $this->post(at("staff/advances/{$advance->id}/approve"))->assertSessionHasNoErrors();

    $this->get(at('reports'))->assertInertia(fn (Assert $page) => $page
        ->component('reports/index')
        ->where('period.costs.currencies.0.currency', 'SSP')
        ->where('period.costs.currencies.0.waitingMinor', 3000)
        ->where('period.costs.currencies.0.expensesMinor', 0)
        ->where('period.expensesMinor', 0)
        ->where('period.costs.currencies.0.advancesGivenMinor', 1000)
        ->where('period.costs.currencies.0.staffPayMinor', 0)
        ->has('period.attendantCash', 1)
        ->where('period.staffPayMinor', 0));
});

it('gives the staff page the open shift\'s pumps, for assigning from the edit modal', function () {
    $yard = forecourt();

    $this->get(at('staff'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('pumps.shift.id', $yard['shift'])
        ->where('pumps.nozzles.0.id', $yard['nozzle'])
        ->where('pumps.nozzles.0.on.0.attendantId', $yard['attendant'])
        ->where('attendants.0.onDuty.0.shiftId', $yard['shift']));
});

it('lets only admins and branch managers add pump attendants', function () {
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
    $holders = collect($catalog['roles'])
        ->filter(fn (array $role) => $role['permissions'] === '*' || in_array('petrol.attendants.manage', $role['permissions'], true))
        ->pluck('key')->values()->all();
    expect($holders)->toBe(['admin', 'manager']);

    forecourt();
    $cashier = $this->platformUser(['name' => 'Deng Cashier']);
    $role = collect($catalog['roles'])->firstWhere('key', 'cashier');
    $this->actingAsMember('acme', $role['permissions'], user: $cashier, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);

    $this->get(at('staff'))->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->post(at('staff'), ['name' => 'Garang', 'employee_code' => 'A9', 'active' => 1, 'stations' => [$this->juba]])->assertForbidden();
});
