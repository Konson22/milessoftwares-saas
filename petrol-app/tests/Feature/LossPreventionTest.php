<?php

use App\Models\Attendant;
use App\Models\AuditLog;
use App\Models\CashTransfer;
use App\Models\CreditEntry;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Expense;
use App\Models\FuelProduct;
use App\Models\FuelReceipt;
use App\Models\FuelSale;
use App\Models\MeterReading;
use App\Models\OfflineRejection;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TankMeasurement;
use App\Petrol\Cashbook;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Miles\SharedModuleKit\Envelope;

/*
| Phase 1 acceptance (docs/audits/petrol-system-audit-2026-12-04.md, §15):
| stock adjustments, meter continuity, fuel reconciliation, receiving,
| reversals, drawer expenses, phone sales, history and isolation.
*/

beforeEach(fn () => petrolWorkspace());

/**
 * Close the forecourt shift at a reading and have a second person approve it.
 */
function closeAndApprove(array $yard, string $closing): void
{
    $first = auth()->user();
    test()->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => $closing]],
    ])->assertSessionHasNoErrors();
    test()->post(at("shifts/{$yard['shift']}/review"));
    manager();
    test()->post(at("shifts/{$yard['shift']}/approve"), ['exception_note' => 'Checked'])->assertSessionHasNoErrors();
    manager($first);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function phoneSale(array $yard, array $extra = []): array
{
    return [
        'id' => (string) Str::uuid(),
        'kind' => 'sale.record',
        'payload' => [
            'nozzle_id' => $yard['nozzle'],
            'litres' => '10',
            'attendant_id' => $yard['attendant'],
            'collected_by' => 'cashier',
            'payments' => [['method_id' => $yard['cash'], 'amount' => '100.00']],
        ] + $extra,
    ];
}

function startDelivery(array $yard, array $input = []): FuelReceipt
{
    test()->post(at('suppliers'), ['name' => 'Nile Fuel']);
    $supplier = test()->asTenant('acme', fn () => Supplier::query()->where('name', 'Nile Fuel')->firstOrFail());
    test()->post(at('deliveries'), $input + [
        'supplier_id' => $supplier->id,
        'tank_id' => $yard['tank'],
        'declared' => '1000',
        'before' => '5000',
        'unit_cost' => '8.00',
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => FuelReceipt::query()->latest('created_at')->firstOrFail());
}

/*
| Stock adjustments (F3)
*/

it('refuses a stale dip once a later dip was posted, and posts a dip only once', function () {
    $yard = forecourt();
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4950'])->assertSessionHasNoErrors();
    $older = $this->asTenant('acme', fn () => TankMeasurement::query()->sole());
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4900'])->assertSessionHasNoErrors();
    $newer = $this->asTenant('acme', fn () => TankMeasurement::query()->whereKeyNot($older->id)->sole());

    manager();
    $this->post(at("measurements/{$older->id}/verify"))->assertSessionHasNoErrors();
    $this->post(at("measurements/{$newer->id}/verify"))->assertSessionHasNoErrors();
    $this->post(at("measurements/{$newer->id}/adjust"))->assertSessionHasErrors('reason');
    $this->post(at("measurements/{$newer->id}/adjust"), ['reason' => 'Count'])->assertSessionHasNoErrors();
    $this->post(at("measurements/{$newer->id}/adjust"), ['reason' => 'Count'])->assertSessionHasNoErrors();
    $this->post(at("measurements/{$older->id}/adjust"), ['reason' => 'Count'])->assertSessionHasErrors('measurement');

    expect(bookLitres($yard['tank']))->toBe(4_900_000)
        ->and($this->asTenant('acme', fn () => StockMovement::query()->where('kind', StockMovement::COUNT)->count()))->toBe(1)
        ->and(collect($this->platform()->moduleEvents['finance'] ?? [])
            ->map(fn (array $event) => Envelope::fromArray($event))
            ->filter(fn (Envelope $event) => $event->eventType === 'finance.stock.adjusted' && $event->payload['kind'] === 'count'))->toHaveCount(1);
});

it('keeps the dip difference when a delivery is posted between the dip and the adjustment', function () {
    $yard = forecourt();
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4900'])->assertSessionHasNoErrors();
    $dip = $this->asTenant('acme', fn () => TankMeasurement::query()->sole());

    $receipt = startDelivery($yard, ['before' => '4900']);
    $this->post(at("deliveries/{$receipt->id}/complete"), ['after' => '5900'])->assertSessionHasNoErrors();
    manager();
    $this->post(at("deliveries/{$receipt->id}/approve"))->assertSessionHasNoErrors();
    expect(bookLitres($yard['tank']))->toBe(6_000_000);

    $this->post(at("measurements/{$dip->id}/verify"))->assertSessionHasNoErrors();
    $this->post(at("measurements/{$dip->id}/adjust"), ['reason' => 'Morning dip'])->assertSessionHasNoErrors();
    expect(bookLitres($yard['tank']))->toBe(5_900_000);
});

it('opens a tank exception for a dip outside tolerance that posting does not close', function () {
    $yard = forecourt();
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4990'])->assertSessionHasNoErrors();
    expect(exceptionsOf('tank_variance'))->toHaveCount(0);
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4800'])->assertSessionHasNoErrors();
    $flag = exceptionsOf('tank_variance');
    expect($flag)->toHaveCount(1)
        ->and((int) $flag[0]->difference_value)->toBe(-200_000);

    $dip = $this->asTenant('acme', fn () => TankMeasurement::query()->where('measured_milli', 4_800_000)->sole());
    manager();
    $this->post(at("measurements/{$dip->id}/verify"))->assertSessionHasNoErrors();
    $this->post(at("measurements/{$dip->id}/adjust"), ['reason' => 'Count'])->assertSessionHasNoErrors();
    expect(exceptionsOf('tank_variance')[0]->status)->toBe(ShiftException::OPEN);
});

/*
| Meter continuity (F2, F15)
*/

it('flags an opening below the last closing and accepts a recorded meter replacement', function () {
    $yard = forecourt();
    closeAndApprove($yard, '1000');
    $first = auth()->user();
    $this->post(at('shifts'), [
        'opening_float' => '100.00',
        'openings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '900']],
    ])->assertSessionHasNoErrors();
    expect((int) exceptionsOf('meter_gap')[0]->difference_value)->toBe(-100_000);

    $second = $this->asTenant('acme', fn () => Shift::query()->where('status', Shift::OPEN)->sole());
    $this->post(at("shifts/{$second->id}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '900']],
    ])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$second->id}/review"));
    manager();
    $this->post(at("shifts/{$second->id}/approve"), ['exception_note' => 'Meter under investigation'])->assertSessionHasNoErrors();
    manager($first);

    $this->travel(1)->minutes();
    $this->post(at('calibration/events'), [
        'nozzle_id' => $yard['nozzle'], 'type' => 'replacement',
        'previous' => '900', 'next' => '0', 'technician' => 'Deng',
    ])->assertSessionHasNoErrors();
    $this->post(at('shifts'), [
        'opening_float' => '100.00',
        'openings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '0']],
    ])->assertSessionHasNoErrors();
    expect(exceptionsOf('meter_gap'))->toHaveCount(1);
});

it('keeps the first reading when a meter is corrected and stops the corrector approving the shift', function () {
    $yard = forecourt();
    $reading = $this->asTenant('acme', fn () => MeterReading::query()->where('kind', MeterReading::OPENING)->sole());
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/review"));
    $corrector = manager();
    $this->put(at("shifts/{$yard['shift']}/readings/{$reading->id}"), ['reading' => '999', 'reason' => 'Misread'])->assertSessionHasNoErrors();

    $row = $this->asTenant('acme', fn () => MeterReading::query()->findOrFail($reading->id));
    expect($row->reading_milli)->toBe(999_000)
        ->and($row->original_milli)->toBe(1_000_000)
        ->and($row->corrected_by)->toBe($corrector->id)
        ->and($row->recorded_by)->not->toBe($corrector->id);

    $this->post(at("shifts/{$yard['shift']}/approve"), ['exception_note' => 'ok'])->assertSessionHasErrors('shift');
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"), ['exception_note' => 'ok'])->assertSessionHasNoErrors();
});

/*
| Fuel reconciliation (F1)
*/

it('accounts for sales and tolerance before raising a fuel exception', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '1100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1100.5']],
    ])->assertSessionHasNoErrors();
    expect(exceptionsOf('fuel_variance'))->toHaveCount(0);

    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift'])->reconciliation_status))->toBe(Shift::RECONCILED);
});

it('raises an exception when recorded sales exceed what the meter shows', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '1100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1050']],
    ])->assertSessionHasNoErrors();
    $flag = exceptionsOf('fuel_variance');
    expect($flag)->toHaveCount(1)
        ->and((int) $flag[0]->difference_value)->toBe(-50_000);
});

it('reconciles a shift once someone not involved settles its last exception', function () {
    $yard = forecourt();
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1300']],
    ])->assertSessionHasNoErrors();
    $submitter = auth()->user();
    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"), ['exception_note' => 'Investigating'])->assertSessionHasNoErrors();
    $flag = exceptionsOf('fuel_variance')[0];

    manager($submitter);
    $this->post(at("exceptions/{$flag->id}/variance"), ['resolution' => 'Pump fault'])->assertSessionHasErrors('exception');
    manager();
    $this->post(at("exceptions/{$flag->id}/resolve"), ['resolution' => 'Paper sales found, posted as a loss.'])->assertSessionHasNoErrors();

    $shift = $this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift']));
    expect($shift->reconciliation_status)->toBe(Shift::RECONCILED)
        ->and($shift->status)->toBe(Shift::APPROVED)
        ->and((int) exceptionsOf('fuel_variance')[0]->difference_value)->toBe(300_000);
});

/*
| Receiving (F4, F5)
*/

it('needs a reason to accept more than the dips show and flags a supplier shortage at night', function () {
    $yard = forecourt();
    closeAndApprove($yard, '1000');
    $receipt = startDelivery($yard, ['supplier_reference' => 'WB-1']);

    $this->post(at("deliveries/{$receipt->id}/complete"), ['after' => '5900', 'accepted' => '1000'])->assertSessionHasErrors('override_reason');
    $this->post(at("deliveries/{$receipt->id}/complete"), ['after' => '5900'])->assertSessionHasNoErrors();

    $short = exceptionsOf('delivery_shortage');
    expect($short)->toHaveCount(1)
        ->and($short[0]->shift_id)->toBeNull()
        ->and((int) $short[0]->difference_value)->toBe(-100_000)
        ->and($this->asTenant('acme', fn () => FuelReceipt::query()->sole()->accepted_milli))->toBe(900_000);
});

it('refuses a delivery past the tank safe fill and keeps a rejected delivery out of stock', function () {
    $yard = forecourt();
    $this->post(at('suppliers'), ['name' => 'Nile Fuel'])->assertSessionHasNoErrors();
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());
    $this->post(at('deliveries'), [
        'supplier_id' => $supplier->id, 'tank_id' => $yard['tank'],
        'declared' => '16000', 'before' => '5000', 'unit_cost' => '8.00',
    ])->assertSessionHasErrors('declared');
    $receipt = startDelivery($yard, ['supplier_reference' => 'WB-7']);
    manager();
    $this->post(at("deliveries/{$receipt->id}/reject"), ['reason' => 'Wrong grade on the tanker'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => FuelReceipt::query()->sole()->status))->toBe(FuelReceipt::REJECTED)
        ->and(bookLitres($yard['tank']))->toBe(5_000_000);
});

it('only starts a delivery from the phone', function () {
    $yard = forecourt();
    $this->post(at('suppliers'), ['name' => 'Nile Fuel'])->assertSessionHasNoErrors();
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());
    $this->actingAsAppMember('acme', petrolPermissions(), branch: $this->juba);
    $this->withHeader('X-Branch-Id', $this->juba)->postJson(at('api/v1/outbox'), [
        'id' => (string) Str::uuid(),
        'kind' => 'fuel.receive',
        'payload' => ['supplier_id' => $supplier->id, 'tank_id' => $yard['tank'], 'declared' => '1000', 'before' => '5000', 'unit_cost' => '8.00'],
    ])->assertOk()->assertJsonPath('status', FuelReceipt::PENDING);
    expect(bookLitres($yard['tank']))->toBe(5_000_000)
        ->and(financeEvents())->not->toContain('finance.bill.received');
});

/*
| Voids and reversals
*/

it('keeps stock down and books a stock loss when dispensed fuel is refunded', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());

    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Customer complaint', 'type' => SaleReversal::REFUND])->assertSessionHasNoErrors();
    $reversal = $this->asTenant('acme', fn () => SaleReversal::query()->sole());
    expect($this->asTenant('acme', fn () => FuelSale::query()->sole()->status))->toBe(FuelSale::POSTED);

    $this->post(at("reversals/{$reversal->id}/approve"))->assertSessionHasErrors('reversal');
    $seller = auth()->user();
    manager();
    $this->post(at("reversals/{$reversal->id}/approve"))->assertSessionHasNoErrors();
    $this->post(at("reversals/{$reversal->id}/approve"))->assertSessionHasNoErrors();

    $events = array_count_values(financeEvents());
    $losses = collect($this->platform()->moduleEvents['finance'] ?? [])
        ->map(fn (array $event) => Envelope::fromArray($event))
        ->filter(fn (Envelope $event) => $event->eventType === 'finance.stock.adjusted' && $event->payload['kind'] === 'write_off')
        ->values();
    expect(bookLitres($yard['tank']))->toBe(4_900_000)
        ->and($this->asTenant('acme', fn () => FuelSale::query()->sole()->status))->toBe(FuelSale::VOIDED)
        ->and($events['finance.invoice.voided'] ?? 0)->toBe(1)
        ->and($losses)->toHaveCount(1)
        ->and($losses[0]->payload['amount_minor'])->toBe(-80_000);

    // The meter moved 100 L: the refunded litres are accounted for, not missing.
    manager($seller);
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1100']],
    ])->assertSessionHasNoErrors();
    expect(exceptionsOf('fuel_variance'))->toHaveCount(0);
});

it('restores stock for fuel returned to the tank and refuses a second cancellation', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    cancelSale($sale->id, 'Put back after a wrong fill', SaleReversal::FUEL_RETURNED);
    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Again', 'type' => SaleReversal::DUPLICATE])->assertSessionHasErrors('reason');
    expect(bookLitres($yard['tank']))->toBe(5_000_000)
        ->and($this->asTenant('acme', fn () => SaleReversal::query()->count()))->toBe(1);
});

it('cancels a credit sale and gives the customer the credit back', function () {
    $yard = forecourt();
    $this->post(at('customers'), ['name' => 'Fleet Co', 'kind' => 'fleet', 'credit_limit' => '5000.00'])->assertSessionHasNoErrors();
    $customer = $this->asTenant('acme', fn () => Customer::query()->sole());
    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'],
        'litres' => '40',
        'attendant_id' => $yard['attendant'],
        'collected_by' => 'cashier',
        'payments' => [['method_id' => $yard['credit'], 'amount' => '400.00', 'customer_id' => $customer->id]],
    ])->assertSessionHasNoErrors();
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());

    cancelSale($sale->id, 'Keyed against the wrong customer', SaleReversal::NOT_DISPENSED);

    $void = $this->asTenant('acme', fn () => CreditEntry::query()->where('kind', CreditEntry::VOID)->sole());
    expect($void->amount_minor)->toBe(-40000)
        ->and(strlen((string) $void->idempotency_key))->toBeLessThanOrEqual(64)
        ->and($this->asTenant('acme', fn () => (int) CreditEntry::query()->where('customer_id', $customer->id)->sum('amount_minor')))->toBe(0);
});

it('does not let the seller decide on cancelling their own sale and holds the shift until decided', function () {
    $yard = forecourt();
    $seller = auth()->user();
    sell($yard, '100', '1000.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    manager();
    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Duplicate', 'type' => SaleReversal::DUPLICATE])->assertSessionHasNoErrors();
    $reversal = $this->asTenant('acme', fn () => SaleReversal::query()->sole());
    manager($seller);
    $this->post(at("reversals/{$reversal->id}/approve"))->assertSessionHasErrors('reversal');

    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '1100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1100']],
    ])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"))->assertSessionHasErrors('shift');
    $this->post(at("reversals/{$reversal->id}/reject"), ['decision_note' => 'It was a real sale'])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/approve"))->assertSessionHasNoErrors();
});

/*
| Drawer expenses
*/

it('keeps a drawer expense in the drawer until someone else approves it', function () {
    $yard = forecourt();
    $category = expenseCategory();
    $this->post(at('expenses'), [
        'category_id' => $category, 'description' => 'Generator diesel', 'amount' => '40.00', 'paid_from' => 'cash',
    ])->assertSessionHasNoErrors();
    $expense = $this->asTenant('acme', fn () => Expense::query()->sole());
    expect($expense->approval_status)->toBe(Expense::PENDING)
        ->and($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'])))->toBe(10000)
        ->and(financeEvents())->not->toContain('finance.cash.moved');

    $this->post(at("expenses/{$expense->id}/approve"))->assertSessionHasErrors('expense');
    manager();
    $this->post(at("expenses/{$expense->id}/approve"))->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/approve"))->assertSessionHasNoErrors();
    // Approval moves no cash (audit 2026-12-07): paying it does, once.
    expect($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'])))->toBe(10000);
    $this->post(at("expenses/{$expense->id}/pay"))->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/pay"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'])))->toBe(6000)
        ->and(array_count_values(financeEvents())['finance.cash.moved'] ?? 0)->toBe(1);
});

it('does not let an unapproved expense hide a drawer shortage', function () {
    $yard = forecourt();
    $category = expenseCategory();
    $this->post(at('expenses'), [
        'category_id' => $category, 'description' => 'Cleaning', 'amount' => '40.00', 'paid_from' => 'cash',
    ])->assertSessionHasNoErrors();
    $expense = $this->asTenant('acme', fn () => Expense::query()->sole());
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '60.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    // A waiting expense moved no cash, so it no longer holds up the shift; the shortage stands.
    $this->post(at("shifts/{$yard['shift']}/approve"))->assertSessionHasNoErrors();
    $this->post(at("expenses/{$expense->id}/reject"), ['decision_note' => 'No receipt'])->assertSessionHasNoErrors();

    $shift = $this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift']));
    expect($shift->cash_difference_minor)->toBe(-4000)
        ->and($this->asTenant('acme', fn () => Expense::query()->sole()->approval_status))->toBe(Expense::REJECTED)
        ->and(exceptionsOf('cash_variance'))->toHaveCount(1);
});

/*
| Phone sales
*/

it('keeps the time a phone sale happened and the price in force then', function () {
    $yard = forecourt();
    $this->travel(2)->hours();
    $product = $this->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole());
    $this->post(at('settings/prices'), ['fuel_product_id' => $product->id, 'selling_price' => '12.00'])->assertSessionHasNoErrors();

    $this->actingAsAppMember('acme', petrolPermissions(), branch: $this->juba);
    $occurred = now()->subMinutes(90)->utc()->toIso8601String();
    $this->withHeaders(['X-Branch-Id' => $this->juba, 'X-Device-Id' => 'phone-0001', 'X-Pending-Count' => '1'])
        ->postJson(at('api/v1/outbox'), phoneSale($yard, ['occurred_at' => $occurred]))->assertOk();

    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    expect($sale->sold_at->utc()->toIso8601String())->toBe($occurred)
        ->and($sale->source)->toBe(FuelSale::OFFLINE)
        ->and($sale->unit_price_minor)->toBe(1000)
        ->and($sale->device_id)->toBe('phone-0001')
        ->and($sale->received_at)->not->toBeNull()
        ->and($this->asTenant('acme', fn () => Device::query()->sole()->pending_count))->toBe(1);
});

it('refuses a late phone sale, keeps it against its shift, and keeps it when let go', function () {
    $yard = forecourt();
    $during = now()->addMinutes(30);
    $this->travel(1)->hours();
    closeAndApprove($yard, '1000');
    $this->travel(1)->hours();
    $this->post(at('shifts'), ['opening_float' => '100.00', 'openings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']]])->assertSessionHasNoErrors();

    $this->actingAsAppMember('acme', petrolPermissions(), branch: $this->juba);
    $body = phoneSale($yard, ['occurred_at' => $during->utc()->toIso8601String()]);
    $headers = ['X-Branch-Id' => $this->juba, 'X-Device-Id' => 'phone-0001'];
    $this->withHeaders($headers)->postJson(at('api/v1/outbox'), $body)->assertStatus(422);
    $this->withHeaders($headers)->postJson(at('api/v1/outbox'), $body)->assertStatus(422);

    $flag = exceptionsOf('offline_refused');
    expect($this->asTenant('acme', fn () => OfflineRejection::query()->sole()->attempts))->toBe(2)
        ->and($flag)->toHaveCount(1)
        ->and($flag[0]->shift_id)->toBe($yard['shift'])
        ->and($this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift'])->reconciliation_status))->toBe(Shift::UNRECONCILED)
        ->and($this->asTenant('acme', fn () => FuelSale::query()->count()))->toBe(0);

    $this->withHeaders($headers)->postJson(at("api/v1/outbox/{$body['id']}/dismiss"), [
        'kind' => 'sale.record', 'payload' => $body['payload'], 'reason' => 'Cannot repost',
    ])->assertOk()->assertJsonPath('status', OfflineRejection::DISMISSED);
    expect($this->asTenant('acme', fn () => OfflineRejection::query()->sole()->status))->toBe(OfflineRejection::DISMISSED)
        ->and(exceptionsOf('offline_refused')[0]->status)->toBe(ShiftException::OPEN);
});

it('records a phone item let go before the station ever saw it', function () {
    $yard = forecourt();
    $this->actingAsAppMember('acme', petrolPermissions(), branch: $this->juba);
    $body = phoneSale($yard, ['occurred_at' => now()->toIso8601String()]);
    $this->withHeaders(['X-Branch-Id' => $this->juba])->postJson(at("api/v1/outbox/{$body['id']}/dismiss"), [
        'kind' => 'sale.record', 'payload' => $body['payload'], 'reason' => 'Entered twice',
    ])->assertOk();
    expect($this->asTenant('acme', fn () => OfflineRejection::query()->sole()->status))->toBe(OfflineRejection::DISMISSED)
        ->and(exceptionsOf('offline_refused'))->toHaveCount(1);
});

it('takes a phone sale stamped in the future as received now and flags the clock', function () {
    $yard = forecourt();
    $this->actingAsAppMember('acme', petrolPermissions(), branch: $this->juba);
    $ahead = now()->addHour()->utc()->toIso8601String();
    $this->withHeaders(['X-Branch-Id' => $this->juba, 'X-Device-Id' => 'phone-0002', 'X-Device-Time' => $ahead])
        ->postJson(at('api/v1/outbox'), phoneSale($yard, ['occurred_at' => $ahead]))->assertOk();
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    expect($sale->clock_flag)->toBeTrue()
        ->and($sale->sold_at->equalTo(now()))->toBeTrue()
        ->and(exceptionsOf('device_clock'))->toHaveCount(1);
});

it('warns at closing when a phone still holds unsent items', function () {
    $yard = forecourt();
    $closer = auth()->user();
    $this->actingAsAppMember('acme', petrolPermissions(), branch: $this->juba);
    $this->withHeaders(['X-Branch-Id' => $this->juba, 'X-Device-Id' => 'phone-0003', 'X-Pending-Count' => '4'])
        ->getJson(at('api/v1/outbox/kit'))->assertOk();
    manager($closer);
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1000']],
    ])->assertSessionHasNoErrors();
    expect((int) exceptionsOf('offline_pending')[0]->actual_value)->toBe(4);
});

/*
| History and isolation
*/

it('never rewrites or deletes an audit row', function () {
    forecourt();
    $row = $this->asTenant('acme', fn () => AuditLog::query()->first());
    expect(fn () => $this->asTenant('acme', fn () => $row->forceFill(['action' => 'changed'])->save()))->toThrow(LogicException::class)
        ->and(fn () => $this->asTenant('acme', fn () => $row->delete()))->toThrow(LogicException::class);
});

it('does not let another branch decide a reversal', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Duplicate', 'type' => SaleReversal::DUPLICATE])->assertSessionHasNoErrors();
    $reversal = $this->asTenant('acme', fn () => SaleReversal::query()->sole());

    $this->actingAsMember('acme', petrolPermissions(), branch: $this->wau);
    $this->put(at('branch'), ['branch_id' => $this->wau]);
    $this->post(at("reversals/{$reversal->id}/approve"))->assertNotFound();
    expect($this->asTenant('acme', fn () => SaleReversal::query()->sole()->status))->toBe(SaleReversal::PENDING);
});

it('does not let another organization see a reversal', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Duplicate', 'type' => SaleReversal::DUPLICATE])->assertSessionHasNoErrors();
    $this->platform()->organization('other');
    $this->asTenant('other', fn () => expect(SaleReversal::query()->count())->toBe(0)
        ->and(ShiftException::query()->count())->toBe(0));
});

/*
| Overview
*/

it('shows unaccounted litres, cash by currency and what is waiting on the overview', function () {
    $yard = forecourt();
    $this->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '90.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1300']],
    ])->assertSessionHasNoErrors();
    $this->post(at("shifts/{$yard['shift']}/review"));
    manager();
    $this->post(at("shifts/{$yard['shift']}/approve"), ['exception_note' => 'Investigating'])->assertSessionHasNoErrors();
    $this->actingAsMember('acme', petrolPermissions(), owner: true);

    $this->get(at('overview'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('overview.lossControl.meteredLitres', '300.000')
            ->where('overview.lossControl.soldLitres', '0.000')
            ->where('overview.lossControl.unaccountedLitres', '300.000')
            ->where('overview.lossControl.unaccountedValue.0', ['currency' => 'SSP', 'minor' => 300000])
            ->where('overview.lossControl.cash.0', ['currency' => 'SSP', 'shortMinor' => 1000, 'overMinor' => 0])
            ->where('overview.lossControl.awaitingReconciliation', 1)
            ->where('overview.lossControl.exceptions.critical', 1));
});

/*
| Authorization (F9, F19, F23, tolerances)
*/

it('does not let a manager at another station edit an attendant or link them to an unknown user', function () {
    $yard = forecourt();
    $attendant = $this->asTenant('acme', fn () => Attendant::query()->findOrFail($yard['attendant']));
    $input = ['name' => 'Renamed', 'employee_code' => $attendant->employee_code, 'active' => 1, 'at_station' => 1];

    $this->put(at("attendants/{$attendant->id}"), $input + ['user_id' => (string) Str::uuid()])->assertSessionHasErrors('user_id');

    $this->actingAsMember('acme', petrolPermissions(), branch: $this->wau);
    $this->put(at('branch'), ['branch_id' => $this->wau]);
    $this->put(at("attendants/{$attendant->id}"), $input)->assertNotFound();

    expect($attendant->refresh()->name)->not->toBe('Renamed');
});

it('only lets the owner or an organisation-wide manager change a fuel grade', function () {
    forecourt();
    $product = $this->asTenant('acme', fn () => FuelProduct::query()->firstOrFail());

    manager();
    $this->put(at("products/{$product->id}"), ['name' => 'Renamed', 'code' => $product->code, 'active' => 1])->assertForbidden();
    expect($product->refresh()->name)->not->toBe('Renamed');

    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at("products/{$product->id}"), ['name' => 'Renamed', 'code' => $product->code, 'active' => 1])->assertSessionHasNoErrors();
    expect($product->refresh()->name)->toBe('Renamed');
});

it('only lets the named cashier refuse a cash handover', function () {
    $yard = forecourt();
    $cashier = auth()->user();
    $seller = $this->platformUser(['name' => 'Amina Seller']);
    $this->asTenant('acme', fn () => Attendant::query()->whereKey($yard['attendant'])->update(['user_id' => $seller->id]));
    $this->actingAsMember('acme', petrolPermissions(), user: $seller, branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('sales'), [
        'nozzle_id' => $yard['nozzle'],
        'litres' => '10',
        'attendant_id' => $yard['attendant'],
        'collected_by' => 'attendant',
        'payments' => [['method_id' => $yard['cash'], 'amount' => '100.00']],
    ])->assertSessionHasNoErrors();
    $this->post(at('cash/remittances'), ['attendant_id' => $yard['attendant'], 'cashier_id' => $cashier->id, 'amount' => '25.00'])->assertSessionHasNoErrors();
    $transfer = $this->asTenant('acme', fn () => CashTransfer::query()->sole());

    manager();
    $this->post(at("cash/transfers/{$transfer->id}/reject"), ['notes' => 'Not mine to refuse'])->assertSessionHasErrors('transfer');
    expect($transfer->refresh()->status)->toBe(CashTransfer::PENDING);
});

it('only lets the owner or an organisation-wide manager loosen tolerances, and audits it', function () {
    forecourt();
    $input = [
        'fuel_litres' => '50', 'fuel_percent' => '5', 'meter_gap_litres' => '0', 'dip_litres' => '20', 'dip_percent' => '0.5',
        'delivery_litres' => '20', 'delivery_percent' => '0.5', 'reversals_per_shift' => '3', 'cash' => ['SSP' => '5.00'],
    ];

    manager();
    $this->post(at('settings/tolerances'), $input)->assertForbidden();

    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->post(at('settings/tolerances'), $input)->assertSessionHasNoErrors();

    $station = $this->asTenant('acme', fn () => Station::query()->where('branch_id', $this->juba)->sole());
    expect($station->tolerances['fuel_milli'])->toBe(50_000)
        ->and($station->tolerances['fuel_bps'])->toBe(500)
        ->and($station->tolerances['cash_minor'])->toBe(['SSP' => 500])
        ->and($this->asTenant('acme', fn () => AuditLog::query()->where('action', 'station.tolerances')->count()))->toBe(1);
});
