<?php

use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\ResourceCategories;

/*
 * ADR-0040 O2 (brief §9–§10, §27): categories hold subcategories; a
 * subcategory inherits its category's specification fields and adds its
 * own; every asset has a subcategory; assets keep the definitions they
 * were registered with; used subcategories are deactivated, not deleted;
 * allocation rules may target one subcategory.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->it = inTenant(function () {
        ResourceCategories::ensure();

        return ResourceCategory::query()->where('key', 'it')->sole();
    });
});

function subcategory(string $name): ResourceSubcategory
{
    return inTenant(fn () => ResourceSubcategory::query()->where('category_id', test()->it->id)->where('name', $name)->sole());
}

it('makes the category types subcategories, links every asset, and follows renames', function () {
    $laptop = subcategory('Laptop');
    $this->post(p('resources'), ['code' => 'CL-1', 'name' => 'A laptop', 'type' => 'Laptop', 'category_id' => $this->it->id])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'CL-2', 'name' => 'A smart board', 'type' => 'Smart board', 'category_id' => $this->it->id])->assertSessionHasNoErrors();
    [$a, $b] = inTenant(fn () => [LogResource::query()->where('code', 'CL-1')->sole(), LogResource::query()->where('code', 'CL-2')->sole()]);
    expect($a->subcategory_id)->toBe($laptop->id)
        ->and($b->subcategory_id)->toBe(subcategory('Smart board')->id);

    $this->put(p("resources/subcategories/{$laptop->id}"), ['name' => 'Laptops'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $a->fresh()->type))->toBe('Laptops');
    $this->get(p('resources/classification'))->assertOk()->assertInertia(fn ($page) => $page->component('resources/classification'));
});

it('inherits category fields, adds and overrides with subcategory fields, and checks them', function () {
    $this->put(p("resources/categories/{$this->it->id}/fields"), ['code' => 'ICT', 'fields' => [
        ['label' => 'MAC address', 'type' => 'text'],
        ['label' => 'Notes on use', 'type' => 'textarea'],
    ]])->assertSessionHasNoErrors();
    $this->post(p('resources/subcategories'), ['category_id' => $this->it->id, 'name' => 'Rugged laptops', 'fields' => [
        ['label' => 'RAM', 'type' => 'integer', 'unit' => 'GB', 'required' => true, 'min' => '4', 'max' => '256'],
        ['label' => 'Ports', 'type' => 'multiselect', 'choices' => 'USB-C, HDMI, Ethernet'],
        ['label' => 'MAC address', 'type' => 'text', 'required' => true],
    ]])->assertSessionHasNoErrors();
    $rugged = subcategory('Rugged laptops');
    $register = fn (array $metadata) => $this->post(p('resources'), [
        'code' => 'CL-10', 'name' => 'Rugged', 'type' => 'Rugged laptops', 'category_id' => $this->it->id, 'subcategory_id' => $rugged->id, 'metadata' => $metadata,
    ]);

    // MAC address required by the subcategory's own definition (it overrides the category's).
    $register([['label' => 'RAM', 'value' => '16']])->assertSessionHasErrors(['metadata' => 'Required for this asset type: MAC address.']);
    $register([['label' => 'RAM', 'value' => '2'], ['label' => 'MAC address', 'value' => 'AA']])->assertSessionHasErrors('metadata.0.value');
    $register([['label' => 'RAM', 'value' => '16'], ['label' => 'MAC address', 'value' => 'AA'], ['label' => 'Ports', 'value' => 'USB-C, VGA']])->assertSessionHasErrors('metadata.2.value');
    $register([['label' => 'RAM', 'value' => '16'], ['label' => 'MAC address', 'value' => 'AA'], ['label' => 'Ports', 'value' => 'HDMI,USB-C'], ['label' => 'Notes on use', 'value' => "Field kit\nwith bag"]])
        ->assertSessionHasNoErrors();
    $asset = inTenant(fn () => LogResource::query()->where('code', 'CL-10')->sole());
    expect($asset->metadata['ports']['value'])->toBe('HDMI, USB-C')
        ->and(collect($asset->spec_fields)->pluck('name')->sort()->values()->all())->toBe(['mac_address', 'notes_on_use', 'ports', 'ram']);

    // A subcategory of another category is refused.
    $this->post(p('resources'), ['code' => 'CL-11', 'name' => 'X', 'type' => 'Car', 'category_id' => inTenant(fn () => ResourceCategory::query()->where('key', 'vehicles')->value('id')), 'subcategory_id' => $rugged->id])
        ->assertSessionHasErrors('subcategory_id');

    // Definitions change; the asset keeps its own and is still edited against them.
    $this->put(p("resources/subcategories/{$rugged->id}"), ['name' => 'Rugged laptops', 'fields' => [['label' => 'Battery serial', 'type' => 'text', 'required' => true]]])->assertSessionHasNoErrors();
    $this->put(p("resources/{$asset->id}"), ['code' => 'CL-10', 'name' => 'Rugged renamed', 'type' => 'Rugged laptops', 'category_id' => $this->it->id,
        'metadata' => [['label' => 'RAM', 'value' => '32'], ['label' => 'MAC address', 'value' => 'AA']]])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $asset->fresh()->metadata['ram']['value']))->toBe('32');
});

it('deactivates used subcategories instead of deleting them, and adds the ICT set once', function () {
    $this->post(p('resources'), ['code' => 'CL-20', 'name' => 'Printer', 'type' => 'Printer', 'category_id' => $this->it->id])->assertSessionHasNoErrors();
    $printer = subcategory('Printer');
    $this->delete(p("resources/subcategories/{$printer->id}"))->assertSessionHasErrors('subcategory');
    $this->put(p("resources/subcategories/{$printer->id}"), ['name' => 'Printer', 'active' => false])->assertSessionHasNoErrors();
    $unused = subcategory('Router');
    $this->delete(p("resources/subcategories/{$unused->id}"))->assertSessionHasNoErrors();

    $this->post(p('resources/classification/preset'))->assertSessionHasNoErrors();
    $count = inTenant(fn () => ResourceSubcategory::query()->count());
    $this->post(p('resources/classification/preset'))->assertSessionHasNoErrors();
    expect(inTenant(fn () => ResourceSubcategory::query()->count()))->toBe($count);
    $ac = inTenant(fn () => ResourceSubcategory::query()->where('name', 'Air Conditioners')->with('category')->sole());
    expect($ac->category->name)->toBe('Cooling Equipment')->and(collect($ac->fields)->pluck('label'))->toContain('Cooling capacity');

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('resources/classification/preset'))->assertForbidden();
});

it('lets an allocation rule apply to one subcategory only', function () {
    $laptop = subcategory('Laptop');
    $this->post(p('allocation-rules'), ['category_id' => $this->it->id, 'subcategory_id' => $laptop->id, 'name' => 'One laptop', 'max_active' => 1])->assertSessionHasNoErrors();
    foreach ([['CL-30', 'Laptop'], ['CL-31', 'Laptop'], ['CL-32', 'Printer']] as [$code, $type]) {
        $this->post(p('resources'), ['code' => $code, 'name' => $code, 'type' => $type, 'category_id' => $this->it->id])->assertSessionHasNoErrors();
    }
    $id = fn ($code) => inTenant(fn () => LogResource::query()->where('code', $code)->value('id'));
    $writer = $this->team['writer']->id;
    $this->post(p("resources/{$id('CL-30')}/custodian"), ['target_type' => 'user', 'target_id' => $writer])->assertSessionHasNoErrors();
    // A printer is IT equipment but not a laptop: the laptop rule does not count it.
    $this->post(p("resources/{$id('CL-32')}/custodian"), ['target_type' => 'user', 'target_id' => $writer])->assertSessionHasNoErrors();
    $this->post(p("resources/{$id('CL-31')}/custodian"), ['target_type' => 'user', 'target_id' => $writer])->assertSessionHasErrors('target_id');
});
