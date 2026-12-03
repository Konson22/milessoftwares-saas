<?php

use App\Logbook\AssetQr;
use App\Logbook\Models\LogResource;
use Illuminate\Support\Facades\Cache;

/*
 * ADR-0039 C2 (brief §9): one lookup for scanners, cameras and typing, by
 * label address, token, asset ID, barcode or serial, inside the member's
 * reach; label sheets by category or place.
 */

const LOOKUP_DEPT = '01a1f5aa-0000-7000-8000-00000000c001';

beforeEach(function () {
    $this->team = team();
    $this->branch = $this->platform()->branch('acme', 'Juba');
    $this->platform()->departments['acme'] = [
        ['id' => LOOKUP_DEPT, 'branch_id' => $this->branch, 'parent_department_id' => null, 'name' => 'ICT', 'code' => 'ICT', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'LBL-001', 'name' => 'Office printer', 'type' => 'Printer', 'barcode' => '5901234123457', 'serial_number' => 'PRN-77', 'department_id' => LOOKUP_DEPT])
        ->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'LBL-002', 'name' => 'HQ generator', 'type' => 'Diesel generator'])->assertSessionHasNoErrors();
    $this->printer = inTenant(fn () => LogResource::query()->where('code', 'LBL-001')->sole());
    $this->server = inTenant(fn () => LogResource::query()->where('code', 'LBL-002')->sole());
});

it('finds an asset by label address, asset ID, barcode or serial, within reach', function () {
    $token = inTenant(fn () => AssetQr::token($this->printer));
    foreach ([route('scan', ['token' => $token]), $token, 'lbl-001', '5901234123457', 'prn-77'] as $q) {
        $this->getJson(p('scan/lookup?q='.urlencode($q)))->assertOk()->assertJsonPath('matches.0.id', $this->printer->id);
    }
    $this->getJson(p('scan/lookup?q=NOPE-9'))->assertNotFound();
    $this->get(p('scan'))->assertOk()->assertInertia(fn ($page) => $page->component('resources/scan'));

    // A branch member does not find the HQ asset, even by its exact ID.
    test()->actingAsMember('acme', rolePermissions('logbook_asset_custodian'), user: test()->platformUser(['name' => 'Branch staff']), branch: $this->branch);
    Cache::flush();
    $this->getJson(p('scan/lookup?q=LBL-002'))->assertNotFound();
    $this->getJson(p('scan/lookup?q=LBL-001'))->assertOk();
});

it('prints label sheets by category or place, for asset officers only', function () {
    $this->get(p('labels'))->assertOk()->assertInertia(fn ($page) => $page->has('labels', 2)->where('labels.0.url', fn ($u) => ! str_contains($u, 'PRN-77')));
    $this->get(p('labels?category='.$this->printer->category_id))->assertInertia(fn ($page) => $page->has('labels', 1)->where('labels.0.code', 'LBL-001'));
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('labels'))->assertForbidden();
});
