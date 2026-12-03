<?php

use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Organization;
use App\Logbook\ResourceCategories;

/*
 * ADR-0040 O4 (brief §16): movements between stores, offices and staff
 * say on both sides the assignment type, office, accountable custodian and
 * branch, with the condition and who received it; history is searchable by
 * path and branch; the register does not move a held asset to another
 * branch, and a corrected branch is a movement too.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    [$this->it, $this->main] = inTenant(function () {
        ResourceCategories::ensure();
        Organization::ensure();

        return [ResourceCategory::query()->where('key', 'it')->sole(), Branch::query()->where('is_main', true)->sole()];
    });
    $this->lead = inTenant(fn () => Person::query()->create(['name' => 'Finance Manager', 'employment_status' => 'active', 'branch_id' => $this->main->id]));
    $this->office = inTenant(fn () => Location::query()->create(['name' => 'Finance office', 'kind' => 'office', 'branch_id' => $this->main->id, 'responsible_person_id' => $this->lead->id]));
    $this->store = inTenant(fn () => Location::query()->create(['name' => 'Main store', 'kind' => 'store', 'branch_id' => $this->main->id]));
});

function pathAsset(string $code): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => $code, 'type' => 'Laptop', 'category_id' => test()->it->id, 'location_id' => test()->store->id])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

/** @return list<string> */
function pathsOf(LogResource $asset): array
{
    return inTenant(fn () => AssetMovement::query()->where('log_resource_id', $asset->id)->orderBy('occurred_at')->orderBy('created_at')->pluck('path')->all());
}

it('records store, office and staff paths with both sides described', function () {
    $laptop = pathAsset('MP-1');
    $custody = fn () => inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $laptop->id)->where('role', 'custodian')->whereNull('ends_on')->sole());

    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->store->id, 'starts_on' => now()->subDays(3)->toDateString()])->assertSessionHasNoErrors();
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->office->id, 'starts_on' => now()->subDays(2)->toDateString()])->assertSessionHasNoErrors();
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id, 'starts_on' => now()->subDay()->toDateString(), 'condition' => 'good'])
        ->assertSessionHasNoErrors();

    // The staff member returns it to the store; an officer confirms receipt.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("custody/{$custody()->id}/return"), ['return_location_id' => $this->store->id, 'condition' => 'fair'])->assertSessionHasNoErrors();
    as_($this->team['manager'], 'logbook_manager');
    $return = inTenant(fn () => AssetHandover::query()->where('kind', 'return')->sole());
    $this->post(p("handovers/{$return->id}/receive"))->assertSessionHasNoErrors();

    expect(pathsOf($laptop))->toBe(['unallocated_to_store', 'store_to_office', 'office_to_staff', 'staff_to_store']);
    $moves = inTenant(fn () => AssetMovement::query()->where('log_resource_id', $laptop->id)->get()->keyBy('path'));
    expect($moves['store_to_office']->to_office_id)->toBe($this->office->id)
        ->and($moves['store_to_office']->to_custodian)->toBe('Finance Manager')
        ->and($moves['office_to_staff']->from_custodian)->toBe('Finance Manager')
        ->and($moves['office_to_staff']->from_office_id)->toBe($this->office->id)
        ->and($moves['office_to_staff']->to_custodian)->toBe('Writer')
        ->and($moves['staff_to_store']->condition)->toBe('fair')
        ->and($moves['staff_to_store']->received_by)->toBe($this->team['manager']->id)
        ->and($moves['staff_to_store']->from_branch_id)->toBe($this->main->id)
        ->and($moves['staff_to_store']->to_branch_id)->toBe($this->main->id);

    // Searchable by path and branch; the export carries the new columns.
    $this->get(p('movements?from_side=office&to_side=staff'))->assertInertia(fn ($page) => $page->has('movements.data', 1)
        ->where('movements.data.0.fromSide', 'office')->where('movements.data.0.fromCustodian', 'Finance Manager'));
    $this->get(p("movements?branch={$this->main->id}"))->assertInertia(fn ($page) => $page->has('movements.data', 4));
    $csv = $this->get(p('movements/export?to_side=store'))->assertOk()->streamedContent();
    expect($csv)->toContain('From assignment')->toContain('Received by')->toContain('Staff,Store');
});

it('keeps a held asset in its branch on the register, and records a corrected branch as a movement', function () {
    $this->post(p('organization/branches'), ['name' => 'Wau', 'code' => 'WAU', 'city' => 'Wau'])->assertRedirect();
    $wau = inTenant(fn () => Branch::query()->where('code', 'WAU')->sole());
    $held = pathAsset('MP-10');
    $spare = pathAsset('MP-11');
    $this->post(p("resources/{$held->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->office->id])->assertSessionHasNoErrors();

    $edit = fn (LogResource $a) => ['code' => $a->code, 'name' => $a->name, 'type' => 'Laptop', 'category_id' => $this->it->id, 'location_id' => $this->store->id, 'branch_id' => $wau->id];
    $this->put(p("resources/{$held->id}"), $edit($held))->assertSessionHasErrors(['branch_id' => 'It is assigned to Finance office: transfer it to the other branch.']);
    expect(inTenant(fn () => $held->fresh()->branch_id))->toBe($this->main->id);

    $this->put(p("resources/{$spare->id}"), $edit($spare))->assertSessionHasNoErrors();
    $move = inTenant(fn () => AssetMovement::query()->where('log_resource_id', $spare->id)->where('kind', 'relocation')->sole());
    expect(inTenant(fn () => $spare->fresh()->branch_id))->toBe($wau->id)
        ->and($move->from_branch_id)->toBe($this->main->id)->and($move->to_branch_id)->toBe($wau->id)
        ->and($move->path)->toBe('unallocated_to_unallocated');
});
