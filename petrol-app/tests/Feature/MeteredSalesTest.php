<?php

use App\Models\FuelProduct;
use App\Models\FuelSale;
use App\Models\MeterReading;
use App\Models\PriceChangeReading;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\StockMovement;
use App\Petrol\Reconciliation;
use App\Petrol\Reports;

/*
| Audit 2026-12-07, G9 and G1. At a bills-only station the litres beyond the
| bills are sold for cash: they leave book stock and become revenue as
| metered sales, priced per price period when the price changed mid-shift.
*/

beforeEach(fn () => petrolWorkspace());

function meteredDay(): array
{
    [$yard, $manager, $amina] = cashDay();
    test()->post(at('settings/station'), [
        'code' => 'JUBA', 'collection_mode' => 'both', 'low_stock_percent' => 15, 'active' => 1, 'sales_entry' => 'bills_only',
    ])->assertSessionHasNoErrors();

    return [$yard, $manager, $amina];
}

function closeAt(array $yard, string $reading, string $counted): void
{
    $assignment = test()->asTenant('acme', fn () => ShiftAssignment::query()->sole());
    test()->post(at("shifts/{$yard['shift']}/submit"), [
        'counted_drawer' => '100.00',
        'closings' => [['nozzle_id' => $yard['nozzle'], 'reading' => $reading]],
        'counts' => [['id' => $assignment->id, 'amount' => $counted]],
    ])->assertSessionHasNoErrors();
}

function meteredSales()
{
    return test()->asTenant('acme', fn () => FuelSale::query()->where('source', FuelSale::METERED)->orderBy('sold_at')->get());
}

it('posts the cash litres of a bills-only interval as a metered sale that leaves stock and counts as revenue', function () {
    [$yard] = meteredDay();
    closeAt($yard, '1100', '1000.00');

    $sales = meteredSales();
    expect($sales)->toHaveCount(1)
        ->and($sales[0]->quantity_milli)->toBe(100000)
        ->and($sales[0]->total_minor)->toBe(100000)
        ->and($sales[0]->status)->toBe(FuelSale::POSTED)
        ->and($sales[0]->payments()->count())->toBe(0)
        ->and(bookLitres($yard['tank']))->toBe(4900000);

    $today = now()->toDateString();
    $period = $this->asTenant('acme', fn () => app(Reports::class)->period(test()->juba, $today, $today, 15));
    expect($period['sales']['total_minor'])->toBe(100000);

    // The cash side is unchanged: 1,000.00 owed, 1,000.00 counted, no fuel variance.
    $detail = $this->asTenant('acme', fn () => app(Reconciliation::class)->detail(Shift::query()->findOrFail($yard['shift'])));
    expect($detail['assignments'][0]['expected_minor'])->toBe(100000)
        ->and($detail['difference_minor'])->toBe(0)
        ->and(exceptionsOf('fuel_variance'))->toHaveCount(0);
    expect(financeEvents())->toContain('finance.invoice.issued');
});

it('posts the metered sale again when the closing reading is corrected, never twice', function () {
    [$yard] = meteredDay();
    closeAt($yard, '1100', '1000.00');
    $closing = $this->asTenant('acme', fn () => MeterReading::query()->where('kind', MeterReading::CLOSING)->sole());

    $this->put(at("shifts/{$yard['shift']}/readings/{$closing->id}"), ['reading' => '1080', 'reason' => 'Misread'])->assertSessionHasNoErrors();

    $sales = meteredSales();
    expect($sales->where('status', FuelSale::POSTED))->toHaveCount(1)
        ->and($sales->where('status', FuelSale::POSTED)->first()->quantity_milli)->toBe(80000)
        ->and($sales->where('status', FuelSale::VOIDED))->toHaveCount(1)
        ->and(bookLitres($yard['tank']))->toBe(4920000);

    // Correcting to the same figure changes nothing.
    $this->put(at("shifts/{$yard['shift']}/readings/{$closing->id}"), ['reading' => '1080', 'reason' => 'Checked'])->assertSessionHasNoErrors();
    expect(meteredSales())->toHaveCount(2);
});

it('does not post metered sales at a station that records every sale', function () {
    [$yard] = cashDay();
    attendantSale($yard, '30');
    closeAt($yard, '1030', '300.00');

    expect(meteredSales())->toHaveCount(0)
        ->and(bookLitres($yard['tank']))->toBe(4970000);
});

it('refuses to cancel a metered sale: it follows the meter', function () {
    [$yard] = meteredDay();
    closeAt($yard, '1100', '1000.00');
    $sale = meteredSales()->first();

    $this->post(at("sales/{$sale->id}/void"), ['reason' => 'Wrong', 'type' => 'correction'])->assertSessionHasErrors('reason');
});

it('prices the litres before and after a mid-shift price change at their own price', function () {
    [$yard] = meteredDay();
    $product = $this->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole());
    $this->travel(1)->hours();
    $this->post(at('settings/prices'), [
        'fuel_product_id' => $product->id, 'selling_price' => '20.00',
        'readings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '1050']],
    ])->assertSessionHasNoErrors();
    $this->travel(1)->hours();
    closeAt($yard, '1100', '1500.00');

    $detail = $this->asTenant('acme', fn () => app(Reconciliation::class)->detail(Shift::query()->findOrFail($yard['shift'])));
    expect($detail['assignments'][0]['expected_minor'])->toBe(150000)
        ->and($detail['difference_minor'])->toBe(0);

    $sales = meteredSales();
    expect($sales)->toHaveCount(2)
        ->and($sales->pluck('total_minor')->all())->toBe([50000, 100000])
        ->and(bookLitres($yard['tank']))->toBe(4900000);
});

it('estimates and flags a price change without a reading, and refuses a reading below the last one', function () {
    [$yard] = meteredDay();
    $product = $this->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole());

    $this->post(at('settings/prices'), [
        'fuel_product_id' => $product->id, 'selling_price' => '20.00',
        'readings' => [['nozzle_id' => $yard['nozzle'], 'reading' => '900']],
    ])->assertSessionHasErrors('readings');

    $this->post(at('settings/prices'), ['fuel_product_id' => $product->id, 'selling_price' => '20.00'])->assertSessionHasNoErrors();
    $row = $this->asTenant('acme', fn () => PriceChangeReading::query()->sole());
    expect($row->estimated)->toBeTrue()
        ->and($row->reading_milli)->toBe(1000000)
        ->and(exceptionsOf('reading_estimated')->first()->severity)->toBe('critical');
});

it('refuses to change the price currency while a shift is open', function () {
    [$yard] = meteredDay();
    $product = $this->asTenant('acme', fn () => FuelProduct::query()->where('code', 'PMS')->sole());

    $this->post(at('settings/prices'), ['fuel_product_id' => $product->id, 'selling_price' => '1.00', 'currency' => 'USD'])
        ->assertSessionHasErrors('currency');
});

it('back-fills metered sales for a bills-only shift approved before they existed, once', function () {
    [$yard, $manager] = meteredDay();
    closeAt($yard, '1010', '100.00');
    // As it was before the fix: approved, nothing metered.
    $this->asTenant('acme', function () use ($yard) {
        foreach (FuelSale::query()->where('source', FuelSale::METERED)->get() as $sale) {
            $sale->payments()->delete();
            StockMovement::query()->where('reference_id', $sale->id)->delete();
            $sale->delete();
        }
        Shift::query()->whereKey($yard['shift'])->update(['status' => Shift::APPROVED, 'approved_by' => auth()->id() ?? Shift::query()->whereKey($yard['shift'])->value('opened_by')]);
    });
    expect(meteredSales())->toHaveCount(0);

    $this->artisan('petrol:metered-backfill')->assertExitCode(2);
    $this->artisan('petrol:metered-backfill', ['--since' => '2000-01-01'])->assertSuccessful();
    expect(meteredSales())->toHaveCount(0);

    $this->artisan('petrol:metered-backfill', ['--since' => '2000-01-01', '--apply' => true])->assertSuccessful();
    $this->artisan('petrol:metered-backfill', ['--since' => '2000-01-01', '--apply' => true])->assertSuccessful();
    expect(meteredSales())->toHaveCount(1)
        ->and(meteredSales()->first()->quantity_milli)->toBe(10_000);
});
