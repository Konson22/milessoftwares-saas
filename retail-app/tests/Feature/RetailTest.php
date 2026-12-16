<?php

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Inventory\Actions\Stock;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Retail\Models\Product;
use App\Modules\Sales\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Miles\SharedModuleKit\Envelope;

/*
| Retail R1 (docs/erp/retail-roadmap.md): the retail application, served by
| at /retail, with its product catalogue and a barcode counter on the
| shared Inventory and Sales engine.
*/

beforeEach(function () {
    config(['platform-client.modules.finance' => 'https://finance.internal/events']);
    $this->travelTo(CarbonImmutable::parse('2026-10-19 10:00'));
    $this->juba = $this->platform()->branch('acme', 'Juba');
    $this->asTenant('acme', fn () => Workspace::query()->create(['display_name' => 'Acme', 'currency' => 'SSP', 'timezone' => 'Africa/Juba']));

    $this->soap = $this->asTenant('acme', fn () => Product::factory()->create(['name' => 'Soap', 'barcode' => '6001234500017', 'sell_price_minor' => 300]));
    $keeper = User::factory()->create();
    $this->asTenant('acme', function () use ($keeper) {
        app(Stock::class)->add($this->soap, $this->juba, 'LOT-1', null, 12, 200, $keeper);
    });
});

function retailUrl(string $path = ''): string
{
    return test()->workspaceUrl('acme', $path, 'retail');
}

/**
 * Signs in someone who sells in the shop, with their till open.
 */
function shopSeller(array $permissions = ['retail.sales.create', 'retail.sales.view']): User
{
    $user = test()->actingAsMember('acme', $permissions, branch: test()->juba, application: 'retail');
    test()->openTill($user, test()->juba);
    assert($user instanceof User);

    return $user;
}

describe('access', function () {
    it('checks retail permissions on the shared screens', function () {
        $this->actingAsMember('acme', ['retail.sales.view'], branch: $this->juba, application: 'retail');

        $this->get(retailUrl('sales/create'))->assertForbidden();
        $this->get(retailUrl('stock'))->assertForbidden();
        $this->get(retailUrl('sales'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('sales/index'));
    });

    it('sends a signed-out visitor to the retail sign-in', function () {
        $this->get(retailUrl('products'))->assertRedirect(retailUrl('auth/login'));
    });
});

describe('the product catalogue', function () {
    it('lists products only', function () {
        $this->actingAsMember('acme', ['retail.products.view'], application: 'retail');

        $this->get(retailUrl('products'))->assertInertia(fn (Assert $page) => $page
            ->component('products/index')
            ->has('products', 1)
            ->where('products.0.name', 'Soap')
            ->where('products.0.tracksExpiry', false)
            ->where('products.0.lastUnitCostMinor', 200)
            ->where('canManage', false));
    });

    it('adds a product with its packs', function () {
        $this->actingAsMember('acme', ['retail.products.view', 'retail.products.manage'], application: 'retail');

        $this->post(retailUrl('products'), [
            'name' => ' Cola 500ml ',
            'unit' => 'bottle',
            'barcode' => '5449000000996',
            'category' => 'Beverages',
            'sell_price' => '1.50',
            'reorder_level' => 24,
            'packs' => [['name' => 'crate', 'units' => 24, 'sell_price' => '30.00']],
        ])->assertRedirect(retailUrl('products'))->assertSessionHasNoErrors();

        $cola = $this->asTenant('acme', fn () => Product::query()->where('barcode', '5449000000996')->with('packs')->sole());
        expect($cola->name)->toBe('Cola 500ml')
            ->and($cola->kind)->toBe('product')
            ->and($cola->tracks_expiry)->toBeFalse()
            ->and($cola->sell_price_minor)->toBe(150)
            ->and($cola->packs->map(fn ($pack) => [$pack->name, $pack->units, $pack->sell_price_minor])->all())->toBe([['crate', 24, 3000]]);
    });

    it('keeps expiry tracking fixed once a product has stock', function () {
        $this->actingAsMember('acme', ['retail.products.manage'], application: 'retail');

        $this->put(retailUrl("products/{$this->soap->id}"), [
            'name' => 'Soap', 'unit' => 'piece', 'sell_price' => '3.00', 'reorder_level' => 5, 'tracks_expiry' => true,
        ])->assertSessionHasErrors('tracks_expiry');

        expect($this->asTenant('acme', fn () => $this->soap->fresh()->tracks_expiry))->toBeFalse();
    });
});

describe('the counter', function () {
    it('sells a scanned product as a retail sale and books it in Finance as retail', function () {
        shopSeller();

        $response = $this->post(retailUrl('sales'), [
            'submission_id' => (string) Str::uuid(),
            'items' => [['item_id' => $this->soap->id, 'quantity' => 2]],
            'payment_method' => 'cash',
            'amount_tendered' => '10.00',
        ])->assertSessionHasNoErrors();

        $sale = $this->asTenant('acme', fn () => Sale::query()->sole());
        $response->assertRedirect(retailUrl("sales/{$sale->id}"));
        expect($sale->application)->toBe('retail')
            ->and($sale->total_minor)->toBe(600)
            ->and($this->asTenant('acme', fn () => (int) Batch::query()->where('item_id', $this->soap->id)->sum('quantity_on_hand')))->toBe(10);

        $invoice = Envelope::fromArray($this->platform()->moduleEvents['finance'][0]);
        expect($invoice->sourceApp)->toBe('retail')
            ->and($invoice->payload['total_minor'])->toBe(600);

        $this->get(retailUrl("sales/{$sale->id}"))->assertInertia(fn (Assert $page) => $page->component('sales/show'));
    });

});
