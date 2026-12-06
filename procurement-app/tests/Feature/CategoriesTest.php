<?php

use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 D7: structured procurement categories. Names typed for a
 * supplier become categories (flagged for review, nothing lost) and the
 * text column follows; the tree has two levels and unique names per level;
 * a parent's supplier list includes its subcategories'; a sourcing event
 * may name an active category and shows who serves it.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['officer'], 'procurement_officer');
});

it('turns typed supplier categories into structured ones, reusing existing names', function () {
    $this->post(p('categories'), ['name' => 'ICT equipment', 'kind' => 'goods'])->assertSessionHasNoErrors();
    $alpha = supplier('Alpha Traders', extra: ['categories' => ['ict  equipment', 'Solar pumps']]);

    $categories = inTenant(fn () => ProcurementCategory::query()->orderBy('name')->get());
    expect($categories->pluck('name')->all())->toBe(['ICT equipment', 'Solar pumps'])
        ->and($categories->firstWhere('name', 'Solar pumps')->needs_review)->toBeTrue()
        ->and($categories->firstWhere('name', 'ICT equipment')->needs_review)->toBeFalse()
        ->and(inTenant(fn () => $alpha->fresh()->categories))->toBe(['ICT equipment', 'Solar pumps']);

    // Changing the list removes links that are gone.
    $this->put(p("suppliers/{$alpha->id}"), ['name' => 'Alpha Traders', 'type' => 'company', 'categories' => ['Solar pumps']])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $alpha->fresh()->categories))->toBe(['Solar pumps']);
});

it('keeps two levels with unique names, and only supplier managers change them', function () {
    $this->post(p('categories'), ['name' => 'WASH equipment', 'kind' => 'goods'])->assertSessionHasNoErrors();
    $wash = inTenant(fn () => ProcurementCategory::query()->where('name', 'WASH equipment')->sole());
    $this->post(p('categories'), ['name' => 'Solar water pumps', 'parent_id' => $wash->id])->assertSessionHasNoErrors();
    $pumps = inTenant(fn () => ProcurementCategory::query()->where('name', 'Solar water pumps')->sole());
    expect($pumps->kind)->toBe('goods')->and($pumps->parent_id)->toBe($wash->id);

    $this->post(p('categories'), ['name' => 'solar  WATER pumps', 'parent_id' => $wash->id])->assertSessionHasErrors('name');
    $this->post(p('categories'), ['name' => 'Panels', 'parent_id' => $pumps->id])->assertSessionHasErrors('parent_id');
    $this->get(p('categories'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('categories', 2)->where('canManage', true));

    as_($this->team['requester'], 'procurement_requester');
    $this->post(p('categories'), ['name' => 'Fuel'])->assertForbidden();
});

it('lists the suppliers of a category with those of its subcategories, and lets an event name it', function () {
    $this->post(p('categories'), ['name' => 'WASH equipment'])->assertSessionHasNoErrors();
    $wash = inTenant(fn () => ProcurementCategory::query()->where('name', 'WASH equipment')->sole());
    $this->post(p('categories'), ['name' => 'Pipes and fittings', 'parent_id' => $wash->id])->assertSessionHasNoErrors();
    $pipes = inTenant(fn () => ProcurementCategory::query()->where('name', 'Pipes and fittings')->sole());
    $pumpCo = supplier('Pump Co', extra: ['categories' => [$wash->id]]);
    $pipeCo = supplier('Pipe Co', extra: ['categories' => [$pipes->id]]);
    supplier('Stationery Ltd');

    $this->get(p("suppliers?category={$wash->id}"))->assertInertia(fn (Assert $page) => $page->has('suppliers', 2));
    $this->get(p("suppliers?category={$pipes->id}"))->assertInertia(fn (Assert $page) => $page->has('suppliers', 1)->where('suppliers.0.name', 'Pipe Co'));

    as_($this->team['requester'], 'procurement_requester');
    $requisition = requisition();
    as_($this->team['approver'], 'procurement_department_approver');
    decide("requisitions/{$requisition->id}/decide");
    as_($this->team['officer'], 'procurement_officer');
    $this->post(p('sourcing'), ['requisition_id' => $requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'category_id' => $wash->id])
        ->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->sole());
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('event.category', 'WASH equipment')
        ->where('event.servingSupplierIds', fn ($ids) => collect($ids)->sort()->values()->all() === collect([$pumpCo->id, $pipeCo->id])->sort()->values()->all()));

    // An inactive category cannot be chosen.
    $this->put(p("categories/{$pipes->id}"), ['name' => 'Pipes and fittings', 'parent_id' => $wash->id, 'active' => false])->assertSessionHasNoErrors();
    $this->put(p("sourcing/{$event->id}"), ['title' => 'x', 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'category_id' => $pipes->id])
        ->assertSessionHasErrors('category_id');
    expect(inTenant(fn () => Supplier::query()->count()))->toBe(3);
});
