<?php

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Inventory\Actions\Locations;
use App\Modules\Inventory\Actions\Stock;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Retail\Models\Product;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Retail after R2 (docs/erp/retail-roadmap.md): the shop's goods on the
| branch's shelves, and batches held back from sale.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-23 10:00'));
    $this->juba = $this->platform()->branch('acme', 'Juba');
    $this->asTenant('acme', fn () => Workspace::query()->create(['display_name' => 'Acme', 'currency' => 'SSP', 'timezone' => 'Africa/Juba']));

    $keeper = User::factory()->create();
    [$this->soap, $this->soapBatch, $this->shelf] = $this->asTenant('acme', function () use ($keeper) {
        $soap = Product::factory()->create(['name' => 'Soap', 'sell_price_minor' => 300]);
        $shelf = app(Locations::class)->create($this->juba, 'Aisle 1');

        return [
            $soap,
            app(Stock::class)->add($soap, $this->juba, 'LOT-1', null, 12, 200, $keeper, location: $shelf),
            $shelf,
        ];
    });
});

function shelfUrl(string $path = ''): string
{
    return test()->workspaceUrl('acme', $path, 'retail');
}

function shopKeeper(array $permissions = ['retail.stock.view', 'retail.stock.adjust', 'retail.stock.hold']): User
{
    $user = test()->actingAsMember('acme', $permissions, branch: test()->juba, application: 'retail');
    assert($user instanceof User);

    return $user;
}

it('adds shelves and moves goods between them', function () {
    shopKeeper();

    $this->post(shelfUrl('locations'), ['name' => 'Back store'])->assertSessionHasNoErrors();
    $back = $this->asTenant('acme', fn () => StockLocation::query()->where('name', 'Back store')->sole());

    $this->post(shelfUrl("batches/{$this->soapBatch->id}/move"), ['from_location_id' => $this->shelf->id, 'to_location_id' => $back->id, 'quantity' => 5])
        ->assertSessionHasNoErrors();

    $this->get(shelfUrl("stock/{$this->soap->id}"))->assertInertia(fn (Assert $page) => $page
        ->component('stock/show')
        ->where('item.label', 'Soap')
        ->where('batches.0.locations', [
            ['id' => $this->shelf->id, 'name' => 'Aisle 1', 'quantity' => 7],
            ['id' => $back->id, 'name' => 'Back store', 'quantity' => 5],
        ])
        ->where('canHold', true));
});

it('holds a batch back from the counter and releases it', function () {
    shopKeeper();

    $this->post(shelfUrl("batches/{$this->soapBatch->id}/hold"), ['status' => 'quarantined', 'reason' => 'Leaking bottles'])->assertSessionHasNoErrors();
    expect($this->soapBatch->fresh()->status)->toBe(Batch::QUARANTINED);

    // Not sellable while held.
    $this->get(shelfUrl('stock'))->assertInertia(fn (Assert $page) => $page->where('rows.0.sellable', 0)->where('rows.0.held', 12));

    $this->post(shelfUrl("batches/{$this->soapBatch->id}/release"))->assertSessionHasNoErrors();
    expect($this->soapBatch->fresh()->status)->toBe(Batch::AVAILABLE);
});

it('needs the hold permission to hold or release', function () {
    shopKeeper(['retail.stock.view', 'retail.stock.adjust']);

    $this->post(shelfUrl("batches/{$this->soapBatch->id}/hold"), ['status' => 'recalled', 'reason' => 'Recall'])->assertForbidden();
    $this->get(shelfUrl("stock/{$this->soap->id}"))->assertInertia(fn (Assert $page) => $page->where('canHold', false));
});
