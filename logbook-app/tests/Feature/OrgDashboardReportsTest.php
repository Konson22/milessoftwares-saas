<?php

use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Models\Verification;
use App\Logbook\Organization;
use App\Logbook\ResourceCategories;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * ADR-0040 O5 (brief §20–§22): the main and branch dashboards reconcile
 * with the register and count each asset once per view; the organization
 * and assignment reports and statements; verification by branch and
 * subcategory with expected/actual branch, assignment and a photo.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    [$this->it, $this->main] = inTenant(function () {
        ResourceCategories::ensure();
        Organization::ensure();

        return [ResourceCategory::query()->where('key', 'it')->sole(), Branch::query()->where('is_main', true)->sole()];
    });
    $this->post(p('organization/branches'), ['name' => 'Wau', 'code' => 'WAU', 'city' => 'Wau'])->assertRedirect();
    $this->wau = inTenant(fn () => Branch::query()->where('code', 'WAU')->sole());
    $this->lead = inTenant(fn () => Person::query()->create(['name' => 'Finance Manager', 'employment_status' => 'active', 'branch_id' => $this->main->id]));
    $this->writerStaff = inTenant(fn () => Person::query()->create(['name' => 'Writer', 'user_id' => $this->team['writer']->id, 'employment_status' => 'active', 'branch_id' => $this->main->id]));
    $this->office = inTenant(fn () => Location::query()->create(['name' => 'Finance office', 'kind' => 'office', 'branch_id' => $this->main->id, 'responsible_person_id' => $this->lead->id]));
    $this->store = inTenant(fn () => Location::query()->create(['name' => 'Main store', 'kind' => 'store', 'branch_id' => $this->main->id]));
    $this->wauStore = inTenant(fn () => Location::query()->create(['name' => 'Wau store', 'kind' => 'store', 'branch_id' => $this->wau->id]));

    $register = function (string $code, string $type, string $location, array $extra = []) {
        $this->post(p('resources'), ['code' => $code, 'name' => $code, 'type' => $type, 'category_id' => $this->it->id, 'location_id' => $location, ...$extra])->assertSessionHasNoErrors();

        return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
    };
    $this->printer = $register('OD-1', 'Printer', $this->office->id, ['purchase_cost' => '500', 'purchase_currency' => 'USD']);
    $this->laptop = $register('OD-2', 'Laptop', $this->office->id, ['purchase_cost' => '900', 'purchase_currency' => 'USD']);
    $this->spare = $register('OD-3', 'Laptop', $this->store->id, ['purchase_cost' => '250000', 'purchase_currency' => 'SSP']);
    $this->post(p("resources/{$this->printer->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->office->id])->assertSessionHasNoErrors();
    $this->post(p("resources/{$this->laptop->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
});

it('reconciles the main and branch dashboards with the register, each asset counted once', function () {
    $response = $this->get(p('organization/dashboard'))->assertOk();
    $page = $response->viewData('page');
    $assignment = collect($page['props']['dashboard']['assignment'])->pluck('value', 'key');
    $organization = collect($page['props']['dashboard']['organization'])->pluck('value', 'key');
    expect($organization['branches'])->toBe(2)->and($organization['assets'])->toBe(3)->and($organization['offices'])->toBe(1)
        ->and($assignment['office'])->toBe(1)->and($assignment['staff'])->toBe(1)->and($assignment['unallocated'])->toBe(1)->and($assignment['store'])->toBe(1)
        // Every asset in use is in exactly one assignment.
        ->and($assignment['office'] + $assignment['staff'] + $assignment['unallocated'] + $assignment['other'])->toBe($organization['assets']);
    $byBranch = collect($page['props']['dashboard']['breakdowns'])->firstWhere('key', 'branch');
    expect($byBranch['rows'][0])->toMatchArray(['label' => $this->main->name, 'value' => 3, 'link' => ['branch' => $this->main->id]]);

    $wau = $this->get(p("organization/dashboard?branch={$this->wau->id}"))->assertOk()->viewData('page');
    expect(collect($wau['props']['dashboard']['organization'])->pluck('value', 'key')['assets'])->toBe(0);
    $this->get(p('organization/dashboard?branch=01a1f5aa-0000-7000-8000-0000000000ff'))->assertNotFound();

    // The figure links open the register on those assets.
    $this->get(p('resources?assignment=office'))->assertOk();
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('organization/dashboard'))->assertForbidden();
});

it('reports branches, offices and staff, and keeps office assets apart from staff assets kept there', function () {
    $rows = fn (string $report, array $query = []) => $this->get(p("reports/center/{$report}".($query !== [] ? '?'.http_build_query($query) : '')))->assertOk()->viewData('page')['props']['rows'];

    $branches = collect($rows('branch_summary'))->keyBy('branch');
    expect($branches[$this->main->name.' (main)'])->toMatchArray(['assets' => 3, 'office' => 1, 'person' => 1, 'unallocated' => 1, 'stores' => 1])
        ->and($branches['Wau']['assets'])->toBe(0);
    expect($rows('branch_summary', ['branch' => $this->wau->id]))->toHaveCount(1);

    $statement = collect($rows('office_statement', ['subject' => $this->office->id]));
    expect($statement->pluck('relation', 'asset')->all())->toBe([
        $this->printer->label() => 'Assigned to the office', $this->laptop->label() => 'Staff asset kept here',
    ])->and($statement->firstWhere('relation', 'Assigned to the office')['accountable'])->toBe('Finance Manager');
    expect($rows('office_statement'))->toBe([]);

    expect(collect($rows('staff_statement', ['subject' => $this->writerStaff->id]))->pluck('asset')->all())->toBe([$this->laptop->label()])
        ->and(collect($rows('staff_statement', ['subject' => $this->lead->id]))->pluck('asset')->all())->toBe([$this->printer->label()]);
    expect(collect($rows('staff_summary'))->firstWhere('staff', 'Finance Manager'))->toMatchArray(['held' => 0, 'accountable' => 1]);
    expect(collect($rows('store_inventory'))->pluck('store')->all())->toBe(['Main store']);
    expect(collect($rows('unallocated_assets'))->pluck('asset')->all())->toBe([$this->spare->label()]);
    expect(collect($rows('custodian_accountability'))->keyBy('custodian')['Finance Manager'])->toMatchArray(['personal' => 0, 'offices' => 1]);

    // Amounts stay in their currency.
    $value = collect($rows('asset_value'))->keyBy('currency');
    expect($value['USD']['total'])->toBe('1400.00')->and($value['SSP']['total'])->toBe('250000.00');
    expect(collect($rows('assets_by_subcategory'))->firstWhere('subcategory', 'Laptop')['assets'])->toBe(2);

    $this->get(p('reports/center/office_statement.xlsx?subject='.$this->office->id))->assertOk();
    $this->get(p('reports/center/branch_summary?branch=01a1f5aa-0000-7000-8000-0000000000ff'))->assertNotFound();
});

it('verifies by branch and subcategory, recording expected and actual branch, assignment and a photo', function () {
    Storage::fake('local');
    $laptopSub = inTenant(fn () => ResourceSubcategory::query()->where('category_id', $this->it->id)->where('name', 'Laptop')->sole());
    $this->post(p('verifications'), ['title' => 'Laptops count', 'branch_id' => $this->main->id, 'subcategory_id' => $laptopSub->id])->assertSessionHasNoErrors();
    $session = inTenant(fn () => Verification::query()->sole());
    $items = inTenant(fn () => $session->items()->get()->keyBy('resource_id'));
    expect($items->keys()->sort()->values()->all())->toBe(collect([$this->laptop->id, $this->spare->id])->sort()->values()->all())
        ->and($items[$this->laptop->id]->expected_assignment)->toBe('staff')->and($items[$this->laptop->id]->expected_custodian)->toBe('Writer')
        ->and($items[$this->spare->id]->expected_assignment)->toBe('unallocated')->and($items[$this->spare->id]->expected_branch_id)->toBe($this->main->id);

    // A subcategory of another category is refused; an office counts what is assigned to it as well.
    $vehicles = inTenant(fn () => ResourceCategory::query()->where('key', 'vehicles')->value('id'));
    $this->post(p('verifications'), ['title' => 'x', 'category_id' => $vehicles, 'subcategory_id' => $laptopSub->id])->assertSessionHasErrors('subcategory_id');

    $url = p("verifications/{$session->id}/items/{$items[$this->spare->id]->id}");
    $this->post($url, ['result' => 'elsewhere', 'seen_location_id' => $this->wauStore->id, 'photo' => UploadedFile::fake()->image('shelf.jpg')])->assertSessionHasNoErrors();
    $item = inTenant(fn () => $items[$this->spare->id]->fresh());
    expect($item->seen_branch_id)->toBe($this->wau->id)->and($item->photo_path)->not->toBeNull();
    Storage::disk('local')->assertExists($item->photo_path);
    $this->get(p("verifications/{$session->id}/items/{$item->id}/photo"))->assertOk();
    $this->get(p("verifications/{$session->id}"))->assertInertia(fn ($page) => $page
        ->where('items', fn ($rows) => collect($rows)->firstWhere('id', $item->id)['branchMismatch'] === true));
    // The count changes no official record by itself.
    expect(inTenant(fn () => $this->spare->fresh()->location_id))->toBe($this->store->id)
        ->and(inTenant(fn () => $this->spare->fresh()->branch_id))->toBe($this->main->id);
});
