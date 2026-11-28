<?php

use App\Logbook\AssetQr;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Verification;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * ADR-0034 phase 4: the phone's asset side. My assets, a scan that opens
 * only an asset of the signed-in workspace, issue and maintenance reports
 * safe to resend, receiving a transfer, and counting by scanning. Plus the
 * web asset dashboard.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

function phApi(string $path): string
{
    return test()->workspaceUrl('acme', 'api/v1/'.ltrim($path, '/'));
}

function phAs(User $user, string $role): void
{
    test()->actingAsAppMember('acme', rolePermissions($role), user: $user);
    Cache::flush();
}

function phAsset(string $code, array $extra = []): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Laptop', ...$extra])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function phToken(LogResource $asset): string
{
    test()->get(p("resources/{$asset->id}"))->assertOk();

    return (string) $asset->fresh()->qr_token;
}

it('lists my assets: in my custody, assigned to me, or on their way to me', function () {
    $mine = phAsset('LAP-01');
    $coming = phAsset('LAP-02');
    $other = phAsset('LAP-03');
    $writer = $this->team['writer'];
    $this->post(p("resources/{$mine->id}/custodian"), ['target_type' => 'user', 'target_id' => $writer->id])->assertSessionHasNoErrors();
    $this->post(p("resources/{$coming->id}/transfers"), ['to_type' => 'user', 'to_id' => $writer->id, 'reason' => 'New officer'])->assertSessionHasNoErrors();
    $transfer = inTenant(fn () => AssetTransfer::query()->sole());
    actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post(p("transfers/{$transfer->id}/approve"))->assertSessionHasNoErrors();

    phAs($writer, 'logbook_contributor');
    $assets = collect($this->getJson(phApi('assets'))->assertOk()->json('assets'))->keyBy('code');
    expect($assets->keys()->sort()->values()->all())->toBe(['LAP-01', 'LAP-02'])
        ->and($assets['LAP-01']['roles'])->toBe(['custodian'])->and($assets['LAP-02']['roles'])->toBe(['incoming'])
        ->and($assets->has($other->code))->toBeFalse();

    $this->getJson(phApi("assets/{$coming->id}"))->assertOk()
        ->assertJsonPath('transfer.reference', $transfer->reference)->assertJsonPath('transfer.canReceive', true);
    // Receiving on the phone; a resend after a lost reply is the same receipt.
    $this->postJson(phApi("transfers/{$transfer->id}/receive"), ['condition' => 'good'])->assertOk()->assertJsonPath('status', 'completed');
    $this->postJson(phApi("transfers/{$transfer->id}/receive"), ['condition' => 'good'])->assertOk()->assertJsonPath('status', 'completed');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'resource.transfer_completed')->count()))->toBe(1);
});

it('opens a scanned label only for an asset of this workspace', function () {
    $asset = phAsset('LAP-01');
    $token = phToken($asset);
    $foreign = inTenant(function () {
        $r = LogResource::query()->create(['code' => 'G-01', 'name' => 'Globex unit', 'type' => 'Laptop', 'kind' => 'asset']);

        return AssetQr::token($r);
    }, 'globex');

    phAs($this->team['viewer'], 'logbook_viewer');
    $this->getJson(phApi('assets/scan?code='.$token))->assertOk()->assertJsonPath('code', 'LAP-01')->assertJsonPath('can.reportIssue', false);
    // The label encodes the scan address; that works too.
    $this->getJson(phApi('assets/scan?code='.urlencode("https://acme.example.test/logbook/a/{$token}")))->assertOk()->assertJsonPath('id', $asset->id);
    $this->getJson(phApi('assets/scan?code=LAP-01'))->assertOk()->assertJsonPath('id', $asset->id);
    $this->getJson(phApi('assets/scan?code='.$foreign))->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->getJson(phApi('assets/scan?code=nothing-here'))->assertNotFound();
});

it('reports issues and requests maintenance from the phone, once per key', function () {
    $asset = phAsset('GEN-01', ['type' => 'Diesel generator']);
    $writer = $this->team['writer'];
    $this->post(p("resources/{$asset->id}/custodian"), ['target_type' => 'user', 'target_id' => $writer->id])->assertSessionHasNoErrors();

    phAs($this->team['reviewer'], 'logbook_contributor');
    $this->postJson(phApi("assets/{$asset->id}/issues"), ['key' => (string) Str::uuid(), 'title' => 'Leak'])->assertForbidden();

    phAs($writer, 'logbook_contributor');
    $this->getJson(phApi("assets/{$asset->id}"))->assertOk()->assertJsonPath('mine', true)->assertJsonPath('can.reportIssue', true);
    $key = (string) Str::uuid();
    $body = ['key' => $key, 'title' => 'Oil leak under the tank', 'severity' => 'high', 'restriction' => 'out_of_service'];
    $first = $this->postJson(phApi("assets/{$asset->id}/issues"), $body)->assertOk()->json('id');
    $this->postJson(phApi("assets/{$asset->id}/issues"), $body)->assertOk()->assertJsonPath('id', $first);
    expect(inTenant(fn () => LogException::query()->where('resource_id', $asset->id)->count()))->toBe(1)
        ->and($asset->fresh()->operational_status)->toBe('out_of_service');
    $this->getJson(phApi("assets/{$asset->id}"))->assertJsonPath('issues.0.id', $first);

    phAs($this->team['other'], 'logbook_technician');
    $mkey = (string) Str::uuid();
    $one = $this->postJson(phApi("assets/{$asset->id}/maintenance"), ['key' => $mkey, 'title' => 'Fix the leak', 'priority' => 'high'])->assertOk()->json('id');
    $this->postJson(phApi("assets/{$asset->id}/maintenance"), ['key' => $mkey, 'title' => 'Fix the leak', 'priority' => 'high'])->assertOk()->assertJsonPath('id', $one);
    expect(inTenant(fn () => Maintenance::query()->where('resource_id', $asset->id)->count()))->toBe(1);
});

it('counts a place by scanning, and refuses a closed count', function () {
    $this->post(p('locations'), ['name' => 'Store', 'active' => true])->assertSessionHasNoErrors();
    $store = inTenant(fn () => Location::query()->where('name', 'Store')->sole());
    $a = phAsset('LAP-01', ['location_id' => $store->id]);
    $b = phAsset('LAP-02', ['location_id' => $store->id]);
    $loose = phAsset('LAP-09');
    $token = phToken($a);

    $inspector = actingAsRole('logbook_inspector', name: 'Inspector');
    $this->post(p('verifications'), ['title' => 'Store count', 'location_id' => $store->id])->assertSessionHasNoErrors();
    $session = inTenant(fn () => Verification::query()->sole());

    phAs($this->team['writer'], 'logbook_contributor');
    $this->getJson(phApi('verifications'))->assertForbidden();

    phAs($inspector, 'logbook_inspector');
    $this->getJson(phApi('assets'))->assertOk()->assertJsonPath('verifications.0.reference', $session->reference);
    $this->postJson(phApi("verifications/{$session->id}/found"), ['code' => $token])->assertOk();
    $this->postJson(phApi("verifications/{$session->id}/found"), ['code' => 'LAP-09'])->assertOk();
    $items = collect($this->getJson(phApi("verifications/{$session->id}"))->assertOk()->json('items'))->keyBy('resourceId');
    expect($items[$a->id]['result'])->toBe('found')->and($items[$loose->id]['expected'])->toBeFalse()->and($items[$b->id]['result'])->toBeNull();
    $this->postJson(phApi("verifications/{$session->id}/items/{$items[$b->id]['id']}"), ['result' => 'missing'])->assertUnprocessable();
    $this->postJson(phApi("verifications/{$session->id}/items/{$items[$b->id]['id']}"), ['result' => 'missing', 'note' => 'Not on the shelf'])->assertOk();

    as_($inspector, 'logbook_inspector');
    $this->post(p("verifications/{$session->id}/close"))->assertSessionHasNoErrors();
    phAs($inspector, 'logbook_inspector');
    $this->postJson(phApi("verifications/{$session->id}/items/{$items[$b->id]['id']}"), ['result' => 'found'])->assertStatus(409);
});

it('shows the asset dashboard with what needs attention', function () {
    $asset = phAsset('LAP-01');
    phAsset('LAP-02');
    $this->put(p("resources/{$asset->id}/operational-status"), ['operational_status' => 'out_of_service', 'operational_note' => 'Screen broken'])->assertSessionHasNoErrors();

    $this->get(p('resources/overview'))->assertOk()->assertInertia(fn ($page) => $page->component('resources/overview')
        ->where('totals.assets', 2)->where('totals.outOfService', 1)->where('totals.noCustodian', 2)
        ->where('attention.outOfService.0.id', $asset->id)->where('reports.costs', true));
});
