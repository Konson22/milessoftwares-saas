<?php

use App\Logbook\AssetStatus;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\ResourceCategories;

/*
 * ADR-0039 phase C1 (brief §7, §8, §10; acceptance scenarios 2, 3, 4, 12):
 * unique asset IDs, duplicate serials flagged for review, typed and
 * required specifications per asset type, procurement references, the
 * RFP statuses derived from records, and issue refused in the states
 * where an asset must not be issued.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->it = inTenant(function () {
        ResourceCategories::ensure();

        return ResourceCategory::query()->where('key', 'it')->sole();
    });
});

function laptopSpecs(array $override = []): array
{
    $values = ['Processor' => 'Intel i5', 'RAM capacity' => '16', 'Storage capacity' => '512', 'Storage type' => 'SSD', ...$override];

    return array_values(array_map(fn ($label, $value) => ['label' => $label, 'value' => $value], array_keys($values), $values));
}

function registerIct(string $code, string $template, array $metadata, array $extra = [])
{
    return test()->post(p('resources'), [
        'code' => $code, 'name' => "{$code} unit", 'type' => $template === 'ict_laptop' ? 'Laptop' : ($template === 'ict_ups' ? 'UPS' : 'Network switch'),
        'category_id' => test()->it->id, 'template' => "starter:{$template}", 'metadata' => $metadata, ...$extra,
    ]);
}

it('refuses a duplicate asset ID, flags a duplicate serial for review and keeps both (scenario 2)', function () {
    registerIct('ICT-001', 'ict_laptop', laptopSpecs(), ['serial_number' => 'SN-ABC'])->assertSessionHasNoErrors();
    registerIct('ICT-001', 'ict_laptop', laptopSpecs(), ['serial_number' => 'SN-XYZ'])->assertSessionHasErrors('code');
    registerIct('ICT-002', 'ict_laptop', laptopSpecs(), ['serial_number' => 'sn-abc'])->assertSessionHasNoErrors();

    $both = inTenant(fn () => LogResource::query()->whereIn('code', ['ICT-001', 'ICT-002'])->orderBy('code')->get());
    expect($both)->toHaveCount(2)->and($both->every(fn ($r) => $r->serial_flagged_at !== null))->toBeTrue();
    $this->get(p("resources/{$both[1]->id}"))->assertInertia(fn ($page) => $page->where('register.serialFlagged', true)
        ->where('register.serialDuplicates.0.label', fn ($l) => str_contains($l, 'ICT-001')));
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->where('resources', fn ($rows) => collect($rows)->where('serialFlagged', true)->count() === 2));

    $this->post(p("resources/{$both[1]->id}/serial-review"), ['reason' => 'ok'])->assertSessionHasErrors('serial_review_note');
    $this->post(p("resources/{$both[1]->id}/serial-review"), ['reason' => 'Typing mistake on the old label; corrected.'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $both[1]->fresh()->serial_reviewed_by))->toBe($this->team['manager']->id);
    // The QR code and the scan address hold no procurement or personal data.
    $this->get(p("resources/{$both[0]->id}"))->assertInertia(fn ($page) => $page->where('qr', fn ($url) => ! str_contains((string) $url, 'SN-') && ! str_contains((string) $url, 'ICT-')));
});

it('checks category specifications by type and requirement (scenario 3)', function () {
    registerIct('ICT-010', 'ict_laptop', laptopSpecs(['RAM capacity' => 'sixteen']))->assertSessionHasErrors('metadata.1.value');
    registerIct('ICT-010', 'ict_laptop', laptopSpecs(['Storage type' => 'Floppy']))->assertSessionHasErrors('metadata.3.value');
    registerIct('ICT-010', 'ict_laptop', [['label' => 'Processor', 'value' => 'Intel i5']])
        ->assertSessionHasErrors(['metadata' => 'Required for this asset type: RAM capacity, Storage capacity, Storage type.']);
    registerIct('ICT-010', 'ict_laptop', laptopSpecs(['MAC address' => 'AA:BB:CC:DD:EE:FF']))->assertSessionHasNoErrors();

    $switch = [['label' => 'Number of network ports', 'value' => '24'], ['label' => 'Port speed', 'value' => '1 Gbps'], ['label' => 'PoE capability', 'value' => 'yes']];
    registerIct('NET-001', 'ict_network_switch', [['label' => 'Number of network ports', 'value' => '24']])->assertSessionHasErrors('metadata');
    registerIct('NET-001', 'ict_network_switch', $switch)->assertSessionHasNoErrors();

    $laptop = inTenant(fn () => LogResource::query()->where('code', 'ICT-010')->sole());
    $sw = inTenant(fn () => LogResource::query()->where('code', 'NET-001')->sole());
    expect($laptop->metadata['ram_capacity'])->toBe(['label' => 'RAM capacity', 'value' => '16', 'unit' => 'GB'])
        ->and($sw->metadata['poe_capability']['value'])->toBe('Yes')
        ->and($sw->template['fields'][1]['choices'])->toContain('10 Gbps');

    // Editing keeps checking against the type the asset was registered with.
    $this->put(p("resources/{$laptop->id}"), ['code' => 'ICT-010', 'name' => 'ICT-010 unit', 'type' => 'Laptop', 'category_id' => $this->it->id,
        'metadata' => laptopSpecs(['Storage capacity' => '1.5'])])->assertSessionHasErrors('metadata.2.value');
});

it('keeps procurement and ownership facts for owned and rented assets (scenario 4)', function () {
    registerIct('ICT-020', 'ict_laptop', laptopSpecs(), [
        'ownership_type' => 'owned', 'supplier' => 'Juba Computers Ltd', 'acquired_on' => '2026-01-10', 'purchase_cost' => '1250.50',
        'purchase_currency' => 'USD', 'purchase_reference' => 'PO-2026-17', 'invoice_reference' => 'INV-889', 'warranty_expires_on' => '2028-01-10',
    ])->assertSessionHasNoErrors();
    registerIct('UPS-001', 'ict_ups', [['label' => 'Power rating', 'value' => '1500']], [
        'type' => 'UPS', 'ownership_type' => 'rented', 'supplier' => 'PowerHire', 'lease_reference' => 'RENT-44', 'warranty_expires_on' => '2027-06-30',
    ])->assertSessionHasNoErrors();
    $owned = inTenant(fn () => LogResource::query()->where('code', 'ICT-020')->sole());
    $rented = inTenant(fn () => LogResource::query()->where('code', 'UPS-001')->sole());
    expect([$owned->ownership_type, $owned->purchase_reference, $owned->invoice_reference, (string) $owned->purchase_cost])->toBe(['owned', 'PO-2026-17', 'INV-889', '1250.50'])
        ->and([$rented->ownership_type, $rented->lease_reference, $rented->warranty_expires_on->toDateString()])->toBe(['rented', 'RENT-44', '2027-06-30']);
});

it('derives the RFP status and refuses issue when assigned, under repair, in transit, lost, damaged or disposed (scenario 12)', function () {
    $store = inTenant(fn () => Location::query()->create(['name' => 'Store']));
    $far = inTenant(fn () => Location::query()->create(['name' => 'Field office']));
    $assets = [];
    foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $x) {
        registerIct("ICT-03{$x}", 'ict_laptop', laptopSpecs(), ['location_id' => $store->id])->assertSessionHasNoErrors();
        $assets[$x] = inTenant(fn () => LogResource::query()->where('code', "ICT-03{$x}")->sole());
    }
    [$writer, $other] = [$this->team['writer']->id, $this->team['other']->id];
    $issue = fn (LogResource $r, string $to) => $this->post(p("resources/{$r->id}/custodian"), ['target_type' => 'user', 'target_id' => $to]);
    expect(inTenant(fn () => AssetStatus::of($assets['A'])))->toBe('in_store');

    // Already assigned: return it first.
    $issue($assets['A'], $writer)->assertSessionHasNoErrors();
    $issue($assets['A'], $other)->assertSessionHasErrors(['target_id' => 'It is allocated to Writer: record its return first.']);
    expect(inTenant(fn () => AssetStatus::of($assets['A']->fresh())))->toBe('assigned');

    // Under repair.
    $this->post(p('maintenance'), ['resource_id' => $assets['B']->id, 'title' => 'Keyboard', 'take_out_of_service' => true])->assertSessionHasNoErrors();
    inTenant(fn () => $assets['B']->forceFill(['operational_status' => 'under_maintenance'])->save());
    $issue($assets['B'], $writer)->assertSessionHasErrors(['target_id' => 'It cannot be issued: it is under repair.']);

    // In transit.
    $this->post(p("resources/{$assets['C']->id}/transfers"), ['to_location_id' => $far->id, 'reason' => 'Field'])->assertSessionHasNoErrors();
    inTenant(fn () => AssetTransfer::query()->where('resource_id', $assets['C']->id)->update(['status' => 'in_transit']));
    $issue($assets['C'], $writer)->assertSessionHasErrors('target_id');
    expect(inTenant(fn () => AssetStatus::of($assets['C'])))->toBe('in_transit');

    // Lost, until found.
    $this->post(p("resources/{$assets['D']->id}/lost"), ['reason' => 'Last seen in meeting room 2 on Monday'])->assertSessionHasNoErrors();
    $issue($assets['D'], $writer)->assertSessionHasErrors(['target_id' => 'It cannot be issued: it is lost.']);
    $this->post(p("resources/{$assets['D']->id}/found"), ['reason' => 'Found in the store cupboard'])->assertSessionHasNoErrors();
    $issue($assets['D'], $writer)->assertSessionHasNoErrors();

    // Damaged.
    inTenant(fn () => $assets['E']->forceFill(['condition' => 'damaged'])->save());
    $issue($assets['E'], $writer)->assertSessionHasErrors(['target_id' => 'It cannot be issued: it is damaged.']);

    // Disposed: never back to issue through ordinary editing.
    inTenant(fn () => $assets['F']->forceFill(['lifecycle_stage' => 'disposed', 'status' => 'retired'])->save());
    $issue($assets['F'], $writer)->assertSessionHasErrors('target_id');
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->where('resources', fn ($rows) => collect($rows)->firstWhere('code', 'ICT-03F')['assetStatus'] === 'disposed'));

    // A contributor cannot report loss or clear serial flags.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("resources/{$assets['A']->id}/lost"), ['reason' => 'x'])->assertForbidden();
});
