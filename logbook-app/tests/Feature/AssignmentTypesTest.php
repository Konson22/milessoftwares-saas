<?php

use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Organization;
use App\Logbook\ResourceCategories;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * ADR-0040 O3 (brief §12–§13, §15–§16): office, staff and unallocated
 * assignments on the one custody engine. An office's custody names an
 * accountable staff member who acknowledges it and is not charged with it
 * personally; whoever holds an asset personally returns it before it goes
 * elsewhere; another branch is reached by a transfer, whose receipt makes
 * that branch accountable; one open custody per asset, in the database too.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    [$this->it, $this->main] = inTenant(function () {
        ResourceCategories::ensure();
        Organization::ensure();

        return [ResourceCategory::query()->where('key', 'it')->sole(), Branch::query()->where('is_main', true)->sole()];
    });
    $writer = $this->team['writer'];
    $this->writerStaff = inTenant(fn () => Person::query()->create(['name' => 'Writer', 'user_id' => $writer->id, 'employment_status' => 'active', 'branch_id' => $this->main->id]));
    $this->finance = inTenant(fn () => Location::query()->create(['name' => 'Finance office', 'kind' => 'office', 'branch_id' => $this->main->id, 'responsible_person_id' => $this->writerStaff->id]));
    $this->store = inTenant(fn () => Location::query()->create(['name' => 'Main store', 'kind' => 'store', 'branch_id' => $this->main->id]));
});

function typedAsset(string $code, string $type = 'Laptop'): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => $code, 'type' => $type, 'category_id' => test()->it->id])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function openCustody(LogResource $asset): ResourceAssignment
{
    return inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $asset->id)->where('role', 'custodian')->whereNull('ends_on')->sole());
}

it('assigns to an office with an accountable custodian who acknowledges it and is not charged with it', function () {
    $printer = typedAsset('AT-1', 'Printer');
    $laptop = typedAsset('AT-2');
    $second = typedAsset('AT-3');
    expect($printer->branch_id)->toBe($this->main->id);
    $this->post(p('allocation-rules'), ['category_id' => $this->it->id, 'name' => 'One IT item each', 'max_active' => 1])->assertSessionHasNoErrors();

    // An office without anyone named: its responsible person answers for it.
    $this->post(p("resources/{$printer->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->finance->id])->assertSessionHasNoErrors();
    $custody = openCustody($printer);
    expect($custody->assignment_type)->toBe('office')->and($custody->accountable_person_id)->toBe($this->writerStaff->id);
    $handover = inTenant(fn () => AssetHandover::query()->where('assignment_id', $custody->id)->sole());
    expect($handover->awaitsHolder())->toBeTrue()->and($handover->accountable_person_id)->toBe($this->writerStaff->id);

    // The office's printer is not the writer's personal allocation: their one IT item is still free.
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    $this->post(p("resources/{$second->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasErrors('target_id');

    // An office with nobody responsible needs someone named.
    $hr = inTenant(fn () => Location::query()->create(['name' => 'HR office', 'kind' => 'office', 'branch_id' => $this->main->id]));
    $this->post(p("resources/{$second->id}/custodian"), ['target_type' => 'location', 'target_id' => $hr->id])->assertSessionHasErrors('accountable_person_id');

    // The accountable custodian acknowledges the office's handover; the form names them.
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('handovers'))->assertInertia(fn ($page) => $page->has('toAcknowledge', 2));
    $this->post(p("handovers/{$handover->id}/acknowledge"))->assertSessionHasNoErrors();
    expect(inTenant(fn () => $handover->fresh()->holder_ack_method))->toBe('in_app');
    as_($this->team['other'], 'logbook_contributor');
    $this->post(p("handovers/{$handover->id}/acknowledge"))->assertForbidden();
    as_($this->team['manager'], 'logbook_manager');
    $this->get(p("handovers/{$handover->id}/pdf"))->assertOk();

    $this->get(p("resources/{$printer->id}"))->assertInertia(fn ($page) => $page->where('custodian.assignmentType', 'office')->where('custodian.accountable', 'Writer'));
    $this->get(p('resources'))->assertInertia(fn ($page) => $page
        ->where('resources', fn ($rows) => collect($rows)->firstWhere('code', 'AT-1')['assignment'] === 'office'
            && collect($rows)->firstWhere('code', 'AT-2')['assignment'] === 'staff'
            && collect($rows)->firstWhere('code', 'AT-3')['assignment'] === 'unallocated'));
});

it('refuses conflicting assignments: a personal holder returns it first, and the database keeps one open custody', function () {
    $laptop = typedAsset('AT-10');
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->finance->id])
        ->assertSessionHasErrors(['target_id' => 'It is allocated to Writer: record its return first.']);
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->store->id])->assertSessionHasErrors('target_id');

    // A savepoint, so the refused insert does not abort the test's own transaction on pgsql.
    expect(fn () => inTenant(fn () => DB::transaction(fn () => ResourceAssignment::query()->create([
        'log_resource_id' => $laptop->id, 'role' => 'custodian', 'location_id' => $this->store->id, 'starts_on' => now()->toDateString(), 'created_by' => $this->team['manager']->id,
    ]))))->toThrow(QueryException::class);

    // Into a store: unallocated, nobody signs.
    $spare = typedAsset('AT-11');
    $this->post(p("resources/{$spare->id}/custodian"), ['target_type' => 'location', 'target_id' => $this->store->id])->assertSessionHasNoErrors();
    $custody = openCustody($spare);
    expect($custody->assignment_type)->toBe('store')
        ->and(inTenant(fn () => AssetHandover::query()->where('assignment_id', $custody->id)->sole()->holder_ack_method))->toBe('not_required');
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->where('resources', fn ($rows) => collect($rows)->firstWhere('code', 'AT-11')['assignment'] === 'store'));
});

it('reaches another branch only by a transfer, whose receipt makes that branch accountable', function () {
    $this->post(p('organization/branches'), ['name' => 'Wau', 'code' => 'WAU', 'city' => 'Wau'])->assertRedirect();
    $wau = inTenant(fn () => Branch::query()->where('code', 'WAU')->sole());
    $wauOffice = inTenant(fn () => Location::query()->create(['name' => 'Wau office', 'kind' => 'office', 'branch_id' => $wau->id]));
    $laptop = typedAsset('AT-20');

    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'location', 'target_id' => $wauOffice->id, 'accountable_person_id' => $this->writerStaff->id])
        ->assertSessionHasErrors(['target_id' => 'That is in another branch: transfer the asset to it.']);
    // An office takes custody through its accountable custodian: name one first.
    $this->post(p("resources/{$laptop->id}/transfers"), ['to_type' => 'location', 'to_id' => $wauOffice->id, 'to_location_id' => $wauOffice->id, 'reason' => 'Wau opening'])
        ->assertSessionHasErrors('to_id');
    $wauStaff = inTenant(fn () => Person::query()->create(['name' => 'Wau Lead', 'employment_status' => 'active', 'branch_id' => $wau->id]));
    inTenant(fn () => $wauOffice->forceFill(['responsible_person_id' => $wauStaff->id])->save());
    $this->post(p("resources/{$laptop->id}/transfers"), ['to_type' => 'location', 'to_id' => $wauOffice->id, 'to_location_id' => $wauOffice->id, 'reason' => 'Wau opening'])
        ->assertSessionHasNoErrors();
    $transfer = inTenant(fn () => AssetTransfer::query()->sole());

    $approver = test()->platformUser(['name' => 'Approver']);
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: $approver);
    $this->post(p("transfers/{$transfer->id}/approve"))->assertSessionHasNoErrors();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('transfers/dispatch'), ['transfer_ids' => [$transfer->id], 'carrier' => 'Driver', 'expected_arrival_on' => now()->addDay()->toDateString(), 'dispatch_condition' => 'good'])
        ->assertSessionHasNoErrors();
    $receiver = test()->platformUser(['name' => 'Wau Storekeeper']);
    test()->actingAsMember('acme', rolePermissions('logbook_manager'), user: $receiver);
    Cache::flush();
    $this->post(p("transfers/{$transfer->id}/receive"), ['received_condition' => 'good'])->assertSessionHasNoErrors();

    $custody = openCustody($laptop);
    expect(inTenant(fn () => $laptop->fresh()->branch_id))->toBe($wau->id)
        ->and($custody->assignment_type)->toBe('office')->and($custody->accountable_person_id)->toBe($wauStaff->id);
    // ADR-0040 O4: the receipt movement names both branches, the office, its custodian and the receiver.
    $receipt = inTenant(fn () => AssetMovement::query()->where('log_resource_id', $laptop->id)->where('kind', 'transfer_receipt')->sole());
    expect($receipt->from_branch_id)->toBe($this->main->id)->and($receipt->to_branch_id)->toBe($wau->id)
        ->and($receipt->to_assignment)->toBe('office')->and($receipt->to_office_id)->toBe($wauOffice->id)
        ->and($receipt->to_custodian)->toBe('Wau Lead')->and($receipt->received_by)->toBe($receiver->id)->and($receipt->condition)->toBe('good');
});
