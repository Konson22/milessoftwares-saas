<?php

use App\Models\CashMovement;
use App\Models\CashTransfer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpensePolicy;
use App\Models\FuelReceipt;
use App\Models\FuelSale;
use App\Models\Safe;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tank;
use App\Models\TankMeasurement;
use App\Petrol\Cashbook;
use App\Petrol\Custody;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| PostgreSQL only: several PHP processes act on the same rows at the same
| moment. Run with DB_CONNECTION=pgsql and a database ending in _test
| (see docs/runbooks/petrol-postgres-tests.md). Each test checks that
| nothing was posted twice, balances add up, and no worker hit a deadlock
| or any error other than a clean refusal.
*/

beforeEach(fn () => petrolWorkspace());

/**
 * @param  list<array<string, mixed>>  $results
 * @return array{ok: int, refused: int}
 */
function outcomes(array $results): array
{
    foreach ($results as $result) {
        expect($result)->not->toHaveKey('exception');
    }

    return [
        'ok' => count(array_filter($results, fn (array $r) => $r['ok'] === true)),
        'refused' => count(array_filter($results, fn (array $r) => isset($r['refused']))),
    ];
}

function outboxCount(string $type): int
{
    return DB::table('platform_outbox')->where('event_type', $type)->count();
}

function saleInput(array $yard, string $litres, ?string $key = null): array
{
    $amount = number_format((float) $litres * 10, 2, '.', '');

    return [
        'nozzle_id' => $yard['nozzle'],
        'litres' => $litres,
        'attendant_id' => $yard['attendant'],
        'collected_by' => 'cashier',
        'idempotency_key' => $key ?? (string) Str::uuid(),
        'payments' => [['method_id' => $yard['cash'], 'amount' => $amount]],
    ];
}

it('never sells more fuel than the tank holds when sales race', function () {
    $yard = forecourt();
    $seller = auth()->id();
    $jobs = array_map(fn () => ['action' => 'sale', 'user' => $seller, 'args' => ['branch' => $this->juba, 'input' => saleInput($yard, '2000')]], range(1, 4));

    $tally = outcomes($this->race($jobs));
    $tank = $this->asTenant('acme', fn () => Tank::query()->findOrFail($yard['tank']));
    $issued = $this->asTenant('acme', fn () => (int) StockMovement::query()->where('kind', StockMovement::SALE)->sum('quantity_milli'));

    expect($tally['ok'])->toBe(2)
        ->and($tally['refused'])->toBe(2)
        ->and($tank->quantity_milli)->toBe(1_000_000)
        ->and($issued)->toBe(-4_000_000)
        ->and($this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::SALE)->count()))->toBe(2)
        ->and(outboxCount('finance.invoice.issued'))->toBe(2);
});

it('posts one sale when the same phone submission arrives three times at once', function () {
    $yard = forecourt();
    $seller = auth()->id();
    $input = saleInput($yard, '10', (string) Str::uuid());
    $tally = outcomes($this->race(array_fill(0, 3, ['action' => 'sale', 'user' => $seller, 'args' => ['branch' => $this->juba, 'input' => $input]])));

    expect($tally['ok'])->toBe(3)
        ->and($this->asTenant('acme', fn () => FuelSale::query()->count()))->toBe(1)
        ->and($this->asTenant('acme', fn () => Tank::query()->findOrFail($yard['tank'])->quantity_milli))->toBe(4_990_000)
        ->and(outboxCount('finance.invoice.issued'))->toBe(1);
});

it('posts a dip adjustment once when approvers race, at the variance found at the dip', function () {
    $yard = forecourt();
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4900'])->assertSessionHasNoErrors();
    $dip = $this->asTenant('acme', fn () => TankMeasurement::query()->sole());
    $checker = manager();
    $this->post(at("measurements/{$dip->id}/verify"))->assertSessionHasNoErrors();
    $other = manager();

    outcomes($this->race([
        ['action' => 'adjust', 'user' => $checker->id, 'args' => ['measurement' => $dip->id]],
        ['action' => 'adjust', 'user' => $other->id, 'args' => ['measurement' => $dip->id]],
        ['action' => 'adjust', 'user' => $checker->id, 'args' => ['measurement' => $dip->id]],
    ]));

    expect($this->asTenant('acme', fn () => StockMovement::query()->where('kind', StockMovement::COUNT)->count()))->toBe(1)
        ->and($this->asTenant('acme', fn () => Tank::query()->findOrFail($yard['tank'])->quantity_milli))->toBe(4_900_000);
});

it('keeps the dip shortage when sales race the adjustment', function () {
    $yard = forecourt();
    $seller = auth()->id();
    $this->post(at("tanks/{$yard['tank']}/measure"), ['method' => 'volume', 'litres' => '4900'])->assertSessionHasNoErrors();
    $dip = $this->asTenant('acme', fn () => TankMeasurement::query()->sole());
    $checker = manager();
    $this->post(at("measurements/{$dip->id}/verify"))->assertSessionHasNoErrors();

    $tally = outcomes($this->race([
        ['action' => 'adjust', 'user' => $checker->id, 'args' => ['measurement' => $dip->id]],
        ['action' => 'sale', 'user' => $seller, 'args' => ['branch' => $this->juba, 'input' => saleInput($yard, '100')]],
        ['action' => 'sale', 'user' => $seller, 'args' => ['branch' => $this->juba, 'input' => saleInput($yard, '100')]],
    ]));

    expect($tally['ok'])->toBe(3)
        ->and($this->asTenant('acme', fn () => Tank::query()->findOrFail($yard['tank'])->quantity_milli))->toBe(4_700_000);
});

it('confirms a cash handover once and never overdraws a safe when outflows race', function () {
    $yard = forecourt();
    $cashier = auth()->user();
    $front = manager();
    $back = manager();
    manager($cashier);
    $this->post(at('cash/safes'), ['name' => 'Front safe', 'code' => 'SF1', 'custodian_user_id' => $front->id])->assertSessionHasNoErrors();
    $this->post(at('cash/safes'), ['name' => 'Back safe', 'code' => 'SF2', 'custodian_user_id' => $back->id])->assertSessionHasNoErrors();
    $safe = $this->asTenant('acme', fn () => Safe::query()->where('code', 'SF1')->sole());
    $other = $this->asTenant('acme', fn () => Safe::query()->where('code', 'SF2')->sole());
    $this->post(at('cash/safes/transfer'), ['safe_id' => $safe->id, 'amount' => '100.00'])->assertSessionHasNoErrors();
    $toSafe = $this->asTenant('acme', fn () => CashTransfer::query()->where('kind', CashTransfer::TO_SAFE)->sole());

    // Three confirmations of the same handover at once: one counts.
    outcomes($this->race(array_fill(0, 3, ['action' => 'confirm', 'user' => $front->id, 'args' => ['transfer' => $toSafe->id, 'counted' => 10000]])));
    expect($this->asTenant('acme', fn () => app(Custody::class)->safeBalance($safe->fresh(), 'SSP')))->toBe(10000)
        ->and($this->asTenant('acme', fn () => app(Cashbook::class)->drawer($yard['shift'])))->toBe(0);

    // Two transfers out of the safe, each for most of it, confirmed at once.
    $transfers = $this->asTenant('acme', fn () => collect([1, 2])->map(fn () => app(Custody::class)
        ->submitBetweenSafes($safe, $other, 7000, null, $front, (string) Str::uuid(), null))->all());
    $tally = outcomes($this->race(array_map(fn (CashTransfer $t) => ['action' => 'confirm', 'user' => $back->id, 'args' => ['transfer' => $t->id, 'counted' => 7000]], $transfers)));

    expect($tally['ok'])->toBe(1)
        ->and($tally['refused'])->toBe(1)
        ->and($this->asTenant('acme', fn () => app(Custody::class)->safeBalance($safe->fresh(), 'SSP')))->toBe(3000)
        ->and($this->asTenant('acme', fn () => app(Custody::class)->safeBalance($other->fresh(), 'SSP')))->toBe(7000);
});

it('takes a drawer expense out once when two approvers race', function () {
    $yard = forecourt();
    $category = $this->asTenant('acme', fn () => ExpenseCategory::query()->create(['name' => 'Operations', 'code' => 'OPS', 'default_type' => 'once', 'active' => true])->id);
    $this->post(at('expenses'), ['category_id' => $category, 'description' => 'Diesel', 'amount' => '40.00', 'paid_from' => 'cash'])->assertSessionHasNoErrors();
    $expense = $this->asTenant('acme', fn () => Expense::query()->sole());
    $one = manager();
    $two = manager();

    outcomes($this->race([
        ['action' => 'expense', 'user' => $one->id, 'args' => ['expense' => $expense->id]],
        ['action' => 'expense', 'user' => $two->id, 'args' => ['expense' => $expense->id]],
    ]));

    // Approval moves no cash (audit 2026-12-07); racing payments take it out once.
    expect($this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::EXPENSE)->count()))->toBe(0)
        ->and($this->asTenant('acme', fn () => Expense::query()->sole()->approval_status))->toBe(Expense::APPROVED);

    outcomes($this->race([
        ['action' => 'expense_pay', 'user' => $one->id, 'args' => ['expense' => $expense->id]],
        ['action' => 'expense_pay', 'user' => $two->id, 'args' => ['expense' => $expense->id]],
    ]));

    expect($this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::EXPENSE)->count()))->toBe(1)
        ->and(outboxCount('finance.cash.moved'))->toBe(1)
        ->and($this->asTenant('acme', fn () => Expense::query()->sole()->payment_status))->toBe(Expense::PAID);
});

it('keeps two self-authorised expenses within the daily limit when a cashier races', function () {
    $yard = forecourt();
    $category = $this->asTenant('acme', fn () => ExpenseCategory::query()->create(['name' => 'Operations', 'code' => 'OPS', 'default_type' => 'once', 'active' => true])->id);
    $this->asTenant('acme', fn () => ExpensePolicy::query()->create([
        'branch_id' => null, 'currency' => Money::currency(), 'cashier_limit_minor' => 5000,
        'cashier_daily_minor' => 6000, 'manager_limit_minor' => null, 'receipt_required' => false,
        'effective_from' => now(), 'created_by' => $yard['shift'],
    ]));
    $cashier = manager();

    outcomes($this->race([
        ['action' => 'expense_record', 'user' => $cashier->id, 'args' => ['branch' => $this->juba, 'category' => $category, 'amount' => 4000]],
        ['action' => 'expense_record', 'user' => $cashier->id, 'args' => ['branch' => $this->juba, 'category' => $category, 'amount' => 4000]],
    ]));

    $self = $this->asTenant('acme', fn () => Expense::query()->where('self_authorised', true)->count());
    expect($self)->toBe(1)
        ->and($this->asTenant('acme', fn () => Expense::query()->count()))->toBe(2)
        ->and(drawerNow($yard['shift']))->toBe(6000);
});

it('cancels a sale once when two approvers race', function () {
    $yard = forecourt();
    sell($yard, '100', '1000.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());
    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Duplicate', 'type' => SaleReversal::DUPLICATE])->assertSessionHasNoErrors();
    $reversal = $this->asTenant('acme', fn () => SaleReversal::query()->sole());
    $one = manager();
    $two = manager();

    outcomes($this->race([
        ['action' => 'reversal', 'user' => $one->id, 'args' => ['reversal' => $reversal->id]],
        ['action' => 'reversal', 'user' => $two->id, 'args' => ['reversal' => $reversal->id]],
    ]));

    expect($this->asTenant('acme', fn () => Tank::query()->findOrFail($yard['tank'])->quantity_milli))->toBe(5_000_000)
        ->and($this->asTenant('acme', fn () => StockMovement::query()->where('kind', StockMovement::VOID)->count()))->toBe(1)
        ->and($this->asTenant('acme', fn () => CashMovement::query()->where('kind', CashMovement::SALE_VOID)->count()))->toBe(1)
        ->and(outboxCount('finance.invoice.voided'))->toBe(1);
});

it('posts an approved delivery to stock once when approvers race', function () {
    $yard = forecourt();
    $this->post(at('suppliers'), ['name' => 'Nile Fuel'])->assertSessionHasNoErrors();
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->sole());
    $this->post(at('deliveries'), ['supplier_id' => $supplier->id, 'tank_id' => $yard['tank'], 'declared' => '1000', 'before' => '5000', 'unit_cost' => '8.00'])->assertSessionHasNoErrors();
    $receipt = $this->asTenant('acme', fn () => FuelReceipt::query()->sole());
    $this->post(at("deliveries/{$receipt->id}/complete"), ['after' => '6000'])->assertSessionHasNoErrors();
    $one = manager();
    $two = manager();

    outcomes($this->race([
        ['action' => 'delivery', 'user' => $one->id, 'args' => ['receipt' => $receipt->id]],
        ['action' => 'delivery', 'user' => $two->id, 'args' => ['receipt' => $receipt->id]],
        ['action' => 'delivery', 'user' => $one->id, 'args' => ['receipt' => $receipt->id]],
    ]));

    expect($this->asTenant('acme', fn () => Tank::query()->findOrFail($yard['tank'])->quantity_milli))->toBe(6_000_000)
        ->and($this->asTenant('acme', fn () => StockMovement::query()->where('kind', StockMovement::RECEIPT)->count()))->toBe(1)
        ->and(outboxCount('finance.bill.received'))->toBe(1);
});

it('keeps every sale that races a closing either inside the shift figures or refused', function () {
    $yard = forecourt();
    $seller = auth()->id();
    $jobs = [['action' => 'submit', 'user' => $seller, 'args' => [
        'shift' => $yard['shift'],
        'drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1030']],
    ]]];
    foreach (range(1, 3) as $i) {
        $jobs[] = ['action' => 'sale', 'user' => $seller, 'args' => ['branch' => $this->juba, 'input' => saleInput($yard, '10')]];
    }
    $results = $this->race($jobs);
    outcomes($results);

    $shift = $this->asTenant('acme', fn () => Shift::query()->findOrFail($yard['shift']));
    $posted = $this->asTenant('acme', fn () => (int) FuelSale::query()->where('shift_id', $shift->id)->where('status', FuelSale::POSTED)->sum('quantity_milli'));
    $variance = $this->asTenant('acme', fn () => ShiftException::query()->where('type', 'fuel_variance')->first());
    $evidenced = $variance === null ? 30_000 : (int) $variance->evidence['sold_milli'];

    expect($results[0]['ok'])->toBeTrue()
        ->and($shift->status)->toBe(Shift::CLOSING_SUBMITTED)
        ->and($posted)->toBe($evidenced);
});
