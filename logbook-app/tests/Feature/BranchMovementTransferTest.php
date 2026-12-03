<?php

use App\Logbook\AssetQr;
use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Notification;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\TransferConsignment;
use App\Logbook\ResourceCategories;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * ADR-0039 phase B (brief §4, §17, §18; acceptance scenarios 1, 10, 11,
 * 18): branch isolation of assets on every path, the permanent movement
 * history, and transfers dispatched, in transit and received per asset,
 * with disputes for what did not arrive in order.
 */

const JUBA_ICT = '01a1f5aa-0000-7000-8000-00000000b001';
const WAU_ICT = '01a1f5aa-0000-7000-8000-00000000b002';

beforeEach(function () {
    $this->team = team();
    $this->juba = $this->platform()->branch('acme', 'Juba');
    $this->wau = $this->platform()->branch('acme', 'Wau');
    $this->platform()->departments['acme'] = [
        ['id' => JUBA_ICT, 'branch_id' => $this->juba, 'parent_department_id' => null, 'name' => 'Juba ICT', 'code' => 'JIC', 'status' => 'active'],
        ['id' => WAU_ICT, 'branch_id' => $this->wau, 'parent_department_id' => null, 'name' => 'Wau ICT', 'code' => 'WIC', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
    inTenant(fn () => ResourceCategories::ensure());
    $this->jubaStore = inTenant(fn () => Location::query()->create(['name' => 'Juba ICT store']));
    $this->wauStore = inTenant(fn () => Location::query()->create(['name' => 'Wau ICT store']));
});

function branchAsset(string $code, string $department, ?Location $at = null): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} laptop", 'type' => 'Laptop', 'department_id' => $department, 'location_id' => $at?->id])
        ->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function asBranchOfficer(string $branch): void
{
    $user = test()->platformUser(['name' => 'Branch Officer']);
    test()->actingAsMember('acme', [...rolePermissions('logbook_ict_officer'), 'logbook.reports.export'], user: $user, branch: $branch);
    Cache::flush();
}

it('isolates branches on the register, direct URLs, scans, reports and exports, while central ICT sees all (scenario 1)', function () {
    $juba = branchAsset('JUB-001', JUBA_ICT);
    $wau = branchAsset('WAU-001', WAU_ICT);
    $orgWide = branchAsset('HQ-001', JUBA_ICT);
    inTenant(fn () => $orgWide->forceFill(['department_id' => null])->save());

    // Central ICT (workspace-wide) sees everything.
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->has('resources', 3));

    asBranchOfficer($this->juba);
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->has('resources', 1)->where('resources.0.code', 'JUB-001'));
    $this->get(p("resources/{$juba->id}"))->assertOk();
    $this->get(p("resources/{$wau->id}"))->assertNotFound();
    $this->get(p("resources/{$orgWide->id}"))->assertNotFound();
    $this->post(p("resources/{$wau->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertNotFound();
    $this->post(p("resources/{$wau->id}/label"))->assertNotFound();
    $wauToken = inTenant(fn () => AssetQr::token($wau));
    $this->get(p("a/{$wauToken}"))->assertNotFound();

    // Reports and their exports follow the same reach.
    $this->get(p('reports?view=assets'))->assertOk()->assertInertia(fn ($page) => $page->where('assets.rows', fn ($rows) => collect($rows)->pluck('id')->all() === [$juba->id]));
    $csv = $this->get(p('reports/assets.csv'))->assertOk()->streamedContent();
    expect($csv)->toContain('JUB-001')->not->toContain('WAU-001')->not->toContain('HQ-001');
});

it('records every movement permanently, with corrections as new rows (scenario 10)', function () {
    $laptop = branchAsset('JUB-010', JUBA_ICT, $this->jubaStore);
    $writer = $this->team['writer'];
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'user', 'target_id' => $writer->id, 'note' => 'New starter'])->assertSessionHasNoErrors();
    $this->put(p("resources/{$laptop->id}"), ['code' => 'JUB-010', 'name' => 'JUB-010 laptop', 'type' => 'Laptop', 'department_id' => JUBA_ICT, 'location_id' => $this->wauStore->id])
        ->assertSessionHasNoErrors();
    $custody = inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $laptop->id)->sole());
    as_($writer, 'logbook_contributor');
    $this->post(p("custody/{$custody->id}/return"), ['return_location_id' => $this->jubaStore->id])->assertSessionHasNoErrors();
    as_($this->team['manager'], 'logbook_manager');
    $return = inTenant(fn () => AssetHandover::query()->where('kind', 'return')->sole());
    $this->post(p("handovers/{$return->id}/receive"))->assertSessionHasNoErrors();

    $moves = inTenant(fn () => AssetMovement::query()->where('log_resource_id', $laptop->id)->orderBy('occurred_at')->orderBy('created_at')->get());
    expect($moves->pluck('kind')->all())->toBe(['issue', 'relocation', 'return'])
        ->and($moves[0]->to_holder)->toBe('Writer')->and($moves[0]->executed_by)->toBe($this->team['manager']->id)->and($moves[0]->reason)->toBe('New starter')
        ->and($moves[1]->from_location)->toBe('Juba ICT store')->and($moves[1]->to_location)->toBe('Wau ICT store')
        ->and($moves[2]->from_holder)->toBe('Writer')->and($moves[2]->to_location)->toBe('Juba ICT store')
        ->and($moves[2]->initiated_by)->toBe($writer->id)->and($moves[2]->source_reference)->toStartWith('HO-');

    // A wrong record is answered by a correction, the original untouched.
    $this->post(p("movements/{$moves[1]->id}/correct"), ['reason' => 'Short'])->assertSessionHasErrors('reason');
    $this->post(p("movements/{$moves[1]->id}/correct"), ['reason' => 'It never left Juba: the location was typed by mistake.'])->assertSessionHasNoErrors();
    $correction = inTenant(fn () => AssetMovement::query()->where('kind', 'correction')->sole());
    expect($correction->corrects_id)->toBe($moves[1]->id)
        ->and(inTenant(fn () => $moves[1]->fresh()->to_location))->toBe('Wau ICT store');

    $this->get(p('movements?search=JUB-010'))->assertOk()->assertInertia(fn ($page) => $page->has('movements.data', 4));
    $csv = $this->get(p('movements/export'))->assertOk()->streamedContent();
    expect($csv)->toContain('Internal relocation')->toContain('JUB-010');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'report.exported')->count()))->toBe(1);

    // Contributors read no movement history; no route changes one.
    as_($writer, 'logbook_contributor');
    $this->get(p('movements'))->assertForbidden();
    if (DB::getDriverName() === 'pgsql') {
        expect(fn () => inTenant(fn () => DB::table('log_asset_movements')->where('id', $moves[0]->id)->update(['reason' => 'x'])))
            ->toThrow(QueryException::class);
    }
});

it('dispatches several assets together, receives them one by one and keeps disputes visible (scenario 11)', function () {
    [$a, $b, $c] = [branchAsset('JUB-021', JUBA_ICT, $this->jubaStore), branchAsset('JUB-022', JUBA_ICT, $this->jubaStore), branchAsset('JUB-023', JUBA_ICT, $this->jubaStore)];
    $writer = $this->team['writer'];
    $this->post(p('transfers/batch'), [
        'resource_ids' => [$a->id, $b->id, $c->id], 'to_type' => 'department', 'to_id' => WAU_ICT, 'to_location_id' => $this->wauStore->id, 'reason' => 'Wau field office opening',
    ])->assertSessionHasNoErrors();
    $transfers = inTenant(fn () => AssetTransfer::query()->orderBy('reference')->get());
    expect($transfers)->toHaveCount(3);

    $approver = test()->platformUser(['name' => 'Approver']);
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: $approver);
    foreach ($transfers as $t) {
        $this->post(p("transfers/{$t->id}/approve"))->assertSessionHasNoErrors();
    }
    // Approved: the asset is held for the transfer; nobody gives its custody away meanwhile.
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("resources/{$a->id}/custodian"), ['target_type' => 'user', 'target_id' => $writer->id])->assertSessionHasErrors('target_id');

    $this->post(p('transfers/dispatch'), ['transfer_ids' => $transfers->pluck('id')->all()])->assertSessionHasErrors('carrier');
    $this->post(p('transfers/dispatch'), [
        'transfer_ids' => $transfers->pluck('id')->all(), 'carrier' => 'Driver Deng (UN convoy)', 'expected_arrival_on' => now()->addDays(2)->toDateString(), 'dispatch_condition' => 'good',
    ])->assertSessionHasNoErrors();
    $consignment = inTenant(fn () => TransferConsignment::query()->sole());
    expect($consignment->reference)->toStartWith('CON-')->and($consignment->status)->toBe('in_transit');
    expect(inTenant(fn () => AssetMovement::query()->where('kind', 'transfer_dispatch')->count()))->toBe(3);
    // Whoever dispatched does not confirm receipt.
    $this->post(p("transfers/{$transfers[0]->id}/receive"))->assertForbidden();

    $receiver = test()->platformUser(['name' => 'Wau Storekeeper']);
    test()->actingAsMember('acme', rolePermissions('logbook_storekeeper'), user: $receiver, branch: $this->wau);
    Cache::flush();
    $this->post(p("transfers/{$transfers[0]->id}/receive"), ['received_condition' => 'good'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $consignment->fresh()->status))->toBe('partially_received');
    $this->post(p("transfers/{$transfers[1]->id}/receive"), ['outcome' => 'missing'])->assertSessionHasErrors('received_note');
    $this->post(p("transfers/{$transfers[1]->id}/receive"), ['outcome' => 'missing', 'received_note' => 'Not on the truck'])->assertSessionHasNoErrors();
    $this->post(p("transfers/{$transfers[2]->id}/receive"), ['outcome' => 'damaged', 'received_condition' => 'poor', 'received_note' => 'Cracked screen'])->assertSessionHasNoErrors();

    $fresh = inTenant(fn () => AssetTransfer::query()->orderBy('reference')->get());
    expect($fresh->pluck('status')->all())->toBe(['completed', 'disputed', 'disputed'])
        ->and(inTenant(fn () => $consignment->fresh()->status))->toBe('disputed');
    // Received and damaged moved; missing did not.
    $moved = inTenant(fn () => [$a->fresh()->location_id, $b->fresh()->location_id, $c->fresh()->location_id]);
    expect($moved)->toBe([$this->wauStore->id, $this->jubaStore->id, $this->wauStore->id]);
    expect(inTenant(fn () => $c->fresh()->condition))->toBe('poor');

    // Disputes are resolved by an approver, not the receiver; then the consignment is received.
    $this->post(p("transfers/{$fresh[2]->id}/resolve"), ['resolution' => 'accepted_damaged', 'resolution_note' => 'Repair raised'])->assertForbidden();
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: $approver);
    $this->post(p("transfers/{$fresh[1]->id}/resolve"), ['resolution' => 'accepted_damaged', 'resolution_note' => 'x'])->assertSessionHasErrors('resolution');
    $this->post(p("transfers/{$fresh[1]->id}/resolve"), ['resolution' => 'lost', 'resolution_note' => 'Police report 44'])->assertSessionHasNoErrors();
    $this->post(p("transfers/{$fresh[2]->id}/resolve"), ['resolution' => 'accepted_damaged', 'resolution_note' => 'Repair raised'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $consignment->fresh()->status))->toBe('received')
        ->and(inTenant(fn () => AssetTransfer::query()->orderBy('reference')->pluck('status')->all()))->toBe(['completed', 'lost', 'completed']);
});

it('reminds about transfers not confirmed by their expected arrival', function () {
    $a = branchAsset('JUB-031', JUBA_ICT, $this->jubaStore);
    $this->post(p("resources/{$a->id}/transfers"), ['to_location_id' => $this->wauStore->id, 'reason' => 'Field use'])->assertSessionHasNoErrors();
    $t = inTenant(fn () => AssetTransfer::query()->sole());
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: test()->platformUser(['name' => 'Approver']));
    $this->post(p("transfers/{$t->id}/approve"))->assertSessionHasNoErrors();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('transfers/dispatch'), ['transfer_ids' => [$t->id], 'carrier' => 'Courier', 'expected_arrival_on' => now()->addDay()->toDateString()])->assertSessionHasNoErrors();

    $this->travel(3)->days();
    Artisan::call('logbook:operations');
    Artisan::call('logbook:operations');
    expect(inTenant(fn () => Notification::query()->where('event', 'transfer.overdue')->where('user_id', $this->team['manager']->id)->count()))->toBe(1);
});
