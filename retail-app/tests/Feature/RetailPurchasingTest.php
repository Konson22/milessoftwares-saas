<?php

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Inventory\Actions\Stock;
use App\Modules\Inventory\Models\Batch;
use App\Modules\MasterData\Models\Supplier;
use App\Modules\Procurement\Models\GoodsReceipt;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\SupplierReturn;
use App\Modules\Retail\Models\Product;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Miles\SharedModuleKit\Envelope;

/*
| Retail R2 (docs/erp/retail-roadmap.md): the shop buys, receives, returns,
| writes off and moves its own products on the shared Procurement and
| Inventory engine.
*/

beforeEach(function () {
    config(['platform-client.modules.finance' => 'https://finance.internal/events']);
    $this->travelTo(CarbonImmutable::parse('2026-10-20 09:00'));
    $this->juba = $this->platform()->branch('acme', 'Juba');
    $this->wau = $this->platform()->branch('acme', 'Wau');
    $this->asTenant('acme', fn () => Workspace::query()->create(['display_name' => 'Acme', 'currency' => 'SSP', 'timezone' => 'Africa/Juba']));
    $this->supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Juba Wholesale']));
    $this->soap = $this->asTenant('acme', fn () => Product::factory()->create(['name' => 'Soap']));
});

function shopUrl(string $path = ''): string
{
    return test()->workspaceUrl('acme', $path, 'retail');
}

function shopBuyer(array $extra = []): void
{
    test()->actingAsMember('acme', ['retail.purchasing.view', 'retail.purchasing.manage', 'retail.purchasing.receive', 'retail.stock.view', ...$extra], branch: test()->juba, application: 'retail');
}

function shopReceive(array $lines, ?PurchaseOrder $order = null, string $reference = 'DN-100')
{
    return test()->post(shopUrl('receipts'), [
        'supplier_id' => test()->supplier->id,
        'purchase_order_id' => $order?->id,
        'supplier_reference' => $reference,
        'received_on' => '2026-10-20',
        'lines' => $lines,
    ]);
}

function shopStock(string $batch = 'LOT-1', int $quantity = 20): Batch
{
    $keeper = User::factory()->create();

    return test()->asTenant('acme', fn () => app(Stock::class)->add(test()->soap, test()->juba, $batch, null, $quantity, 150, $keeper));
}

describe('purchase orders and deliveries', function () {
    it('orders and receives products as the shop, undated, and bills Finance as retail', function () {
        shopBuyer();

        $this->post(shopUrl('purchase-orders'), [
            'supplier_id' => $this->supplier->id,
            'lines' => [['item_id' => $this->soap->id, 'quantity' => 24, 'unit_cost' => '1.50']],
        ])->assertSessionHasNoErrors();
        $order = $this->asTenant('acme', fn () => PurchaseOrder::query()->with('lines')->sole());
        expect($order->application)->toBe('retail');
        $this->post(shopUrl("purchase-orders/{$order->id}/ordered"))->assertSessionHasNoErrors();

        shopReceive([[
            'item_id' => $this->soap->id, 'purchase_order_line_id' => $order->lines[0]->id,
            'batch_number' => 'LOT-1', 'quantity' => 24, 'unit_cost' => '1.50',
        ]], $order)->assertSessionHasNoErrors();

        $receipt = $this->asTenant('acme', fn () => GoodsReceipt::query()->sole());
        $batch = $this->asTenant('acme', fn () => Batch::query()->sole());
        expect($receipt->application)->toBe('retail')
            ->and($batch->expires_on)->toBeNull()
            ->and($batch->quantity_on_hand)->toBe(24);

        $bill = Envelope::fromArray($this->platform()->moduleEvents['finance'][0]);
        expect($bill->eventType)->toBe('finance.bill.received')
            ->and($bill->sourceApp)->toBe('retail')
            ->and($bill->payload['total_minor'])->toBe(3600);

        $this->get(shopUrl("receipts/{$receipt->id}"))->assertInertia(fn (Assert $page) => $page->component('receipts/show'));
        $this->get(shopUrl('receipts/create'))->assertInertia(fn (Assert $page) => $page
            ->component('receipts/create')
            ->has('items', 1)
            ->where('items.0.tracksExpiry', false));
    });

    it('receives the same delivery note once, however it is typed', function () {
        shopBuyer();
        $line = ['item_id' => $this->soap->id, 'batch_number' => 'LOT-1', 'quantity' => 5, 'unit_cost' => '1.00'];

        shopReceive([$line], reference: 'DN-100')->assertSessionHasNoErrors();
        shopReceive([$line], reference: ' dn-100 ')->assertSessionHasErrors(['supplier_reference' => 'dn-100 from Juba Wholesale was already received as GRN-00001.']);
        shopReceive([$line], reference: 'DN-101')->assertSessionHasNoErrors();

        expect($this->asTenant('acme', fn () => (int) Batch::query()->sum('quantity_on_hand')))->toBe(10)
            ->and($this->platform()->moduleEvents['finance'])->toHaveCount(2);
    });

    it('returns goods from a shop delivery as retail', function () {
        shopBuyer();
        shopReceive([['item_id' => $this->soap->id, 'batch_number' => 'LOT-1', 'quantity' => 10, 'unit_cost' => '1.00']])->assertSessionHasNoErrors();
        $receipt = $this->asTenant('acme', fn () => GoodsReceipt::query()->with('lines')->sole());

        $this->get(shopUrl("receipts/{$receipt->id}/return"))->assertInertia(fn (Assert $page) => $page->component('supplier-returns/create'));
        $this->post(shopUrl("receipts/{$receipt->id}/returns"), [
            'returned_on' => '2026-10-20',
            'reason' => 'Crushed boxes',
            'quantities' => [$receipt->lines[0]->id => 3],
        ])->assertSessionHasNoErrors();

        $return = $this->asTenant('acme', fn () => SupplierReturn::query()->sole());
        expect($return->application)->toBe('retail')
            ->and($this->asTenant('acme', fn () => (int) Batch::query()->sum('quantity_on_hand')))->toBe(7);
        $this->get(shopUrl("supplier-returns/{$return->id}"))->assertOk();
    });
});
