<?php

use App\Models\FuelReceipt;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Supplier;
use App\Models\TankMeasurement;

/*
| Phase 1 (docs/audits/petrol-system-audit-2026-12-04.md): every litre and
| every movement of money reconciles, and a difference stays visible until
| someone accountable resolves it. F1-F4 are the audit's reproduced findings.
*/

beforeEach(fn () => petrolWorkspace());

it('F1: raises an unresolved exception for 300 L dispensed with no recorded sales', function () {
    $yard = forecourt();
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1300']],
    ])->assertSessionHasNoErrors();

    $found = exceptionsOf('fuel_variance');
    expect($found)->toHaveCount(1)
        ->and($found[0]->status)->toBe(ShiftException::OPEN)
        ->and($found[0]->severity)->toBe(ShiftException::CRITICAL)
        ->and((int) $found[0]->actual_value)->toBe(300_000)
        ->and((int) $found[0]->expected_value)->toBe(0)
        ->and((int) $found[0]->difference_value)->toBe(300_000)
        ->and($found[0]->unit)->toBe('L');

    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"))->assertSessionHasErrors('exception_note');
    $this->post(at("shifts/{$yard['shift']}/approve"), ['exception_note' => 'Closing now, investigating the pump.'])->assertSessionHasNoErrors();

    $shift = $this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift']));
    expect($shift->status)->toBe(Shift::APPROVED)
        ->and($shift->reconciliation_status)->toBe('unreconciled')
        ->and(exceptionsOf('fuel_variance')[0]->status)->toBe(ShiftException::OPEN);
});

it('F2: does not silently accept a 500 L gap between the last closing and the next opening', function () {
    $yard = forecourt();
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"))->assertSessionHasNoErrors();

    $this->post(at('shifts'), [
        'opening_float' => '100.00',
        'openings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1500']],
    ])->assertSessionHasNoErrors();

    $gap = exceptionsOf('meter_gap');
    expect($gap)->toHaveCount(1)
        ->and($gap[0]->severity)->toBe(ShiftException::CRITICAL)
        ->and($gap[0]->status)->toBe(ShiftException::OPEN)
        ->and((int) $gap[0]->expected_value)->toBe(1_000_000)
        ->and((int) $gap[0]->actual_value)->toBe(1_500_000)
        ->and((int) $gap[0]->difference_value)->toBe(500_000);
});

it('F3: keeps a 100 L dip shortage on the books when fuel is sold before the adjustment is posted', function () {
    $yard = forecourt();
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4900'])->assertSessionHasNoErrors();
    $dip = $this->asTenant('acme', fn () => TankMeasurement::query()->sole());

    sell($yard, '100', '1000.00');
    expect(bookLitres($yard['tank']))->toBe(4_900_000);

    manager();
    $this->post(at("measurements/{$dip->id}/verify"))->assertSessionHasNoErrors();
    $this->post(at("measurements/{$dip->id}/adjust"), ['reason' => 'Dip confirmed by two people'])->assertSessionHasNoErrors();

    expect(bookLitres($yard['tank']))->toBe(4_800_000)
        ->and((int) $this->asTenant('acme', fn () => TankMeasurement::query()->sole()->adjustment_milli))->toBe(-100_000);
});

it('F4: does not let one person put received fuel into stock outside the delivery workflow', function () {
    $yard = forecourt();
    $this->post(at('suppliers'), ['name' => 'Nile Fuel'])->assertSessionHasNoErrors();
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());

    $this->post(at('receipts'), [
        'supplier_id' => $supplier->id, 'tank_id' => $yard['tank'],
        'declared' => '1000', 'measured' => '1000', 'unit_cost' => '7.50',
    ])->assertSessionHasErrors('before');
    expect(bookLitres($yard['tank']))->toBe(5_000_000);

    $this->post(at('receipts'), [
        'supplier_id' => $supplier->id, 'tank_id' => $yard['tank'],
        'declared' => '1000', 'before' => '5000', 'unit_cost' => '7.50',
    ])->assertSessionHasNoErrors();
    $receipt = $this->asTenant('acme', fn () => FuelReceipt::query()->sole());
    expect($receipt->status)->toBe(FuelReceipt::PENDING)
        ->and(bookLitres($yard['tank']))->toBe(5_000_000);

    $this->post(at("deliveries/{$receipt->id}/complete"), ['after' => '6000'])->assertSessionHasNoErrors();
    $this->post(at("deliveries/{$receipt->id}/approve"))->assertSessionHasErrors('receipt');
    expect(bookLitres($yard['tank']))->toBe(5_000_000);

    manager();
    $this->post(at("deliveries/{$receipt->id}/approve"))->assertSessionHasNoErrors();
    expect(bookLitres($yard['tank']))->toBe(6_000_000);
});
