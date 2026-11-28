<?php

use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\LogResource;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * ADR-0036 phase 5: bookings on the phone. Browse bookable assets with
 * availability, send a request (safe to resend), confirm a release, and
 * the desk's release and check-in from a scan, each with its key.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 08:00:00');
    $this->team = team();
    bpAs($this->team['manager'], 'logbook_manager');
    foreach ([['VEH-01', 'Land Cruiser'], ['VEH-02', 'Hilux']] as [$code, $name]) {
        $this->post(p('resources'), ['code' => $code, 'name' => $name, 'type' => 'Car'])->assertSessionHasNoErrors()->assertRedirect();
    }
    $this->post(p('resources'), ['code' => 'GEN-01', 'name' => 'Generator', 'type' => 'Generator'])->assertSessionHasNoErrors()->assertRedirect();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->put(p("resources/categories/{$this->car->category_id}/booking"), [
        'usage' => 'temporary', 'approval_required' => false, 'temporary_custody' => true, 'accessories' => ['Spare tyre'],
    ])->assertSessionHasNoErrors()->assertRedirect();
});

/** Signed in on the web and on the phone, as one member. */
function bpAs(User $user, string $role): void
{
    test()->actingAsMember('acme', rolePermissions($role), user: $user);
    test()->actingAsAppMember('acme', rolePermissions($role), user: $user);
    Cache::flush();
}

function bpApi(string $path): string
{
    return test()->workspaceUrl('acme', 'api/v1/'.ltrim($path, '/'));
}

function bpSend(array $extra = [])
{
    return test()->postJson(bpApi('bookings/requests'), [
        'key' => (string) Str::uuid(), 'purpose' => 'Field visit', 'starts_at' => '2026-12-01 09:00', 'ends_at' => '2026-12-01 17:00',
        'lines' => [['resource_id' => test()->car->id]], ...$extra,
    ]);
}

/** A request by the writer, allocated by the manager. */
function bpAllocated(): AssetAllocation
{
    bpAs(test()->team['writer'], 'logbook_contributor');
    $req = bpSend()->assertOk()->json();
    bpAs(test()->team['manager'], 'logbook_manager');
    $line = inTenant(fn () => AssetRequest::query()->findOrFail($req['id'])->lines()->firstOrFail());
    test()->post(p("requests/{$req['id']}/lines/{$line->id}/allocate"), ['resource_ids' => [test()->car->id]])->assertSessionHasNoErrors()->assertRedirect();

    return inTenant(fn () => AssetAllocation::query()->where('status', 'active')->sole());
}

test('a requester browses bookable assets with their availability, no names', function () {
    bpAllocated();
    bpAs($this->team['other'], 'logbook_contributor');
    $assets = $this->getJson(bpApi('bookings/assets?from=2026-12-01 10:00&to=2026-12-01 12:00'))->assertOk()->json('assets');
    // The generator has no booking rule: not listed.
    expect(collect($assets)->pluck('code')->all())->toBe(['VEH-01', 'VEH-02']);
    expect($assets[0]['free'])->toBeFalse()->and($assets[0]['busy'])->toBe(['Booked internally (2026-12-01 09:00 to 2026-12-01 17:00)'])
        ->and($assets[1]['free'])->toBeTrue();
    $this->getJson(bpApi('bookings/assets?from=2026-12-01 12:00&to=2026-12-01 10:00'))->assertUnprocessable();
});

test('a request sent twice with one key is one request, and a refusal leaves no draft', function () {
    bpAs($this->team['writer'], 'logbook_contributor');
    $key = (string) Str::uuid();
    $first = bpSend(['key' => $key])->assertOk()->json();
    $again = bpSend(['key' => $key])->assertOk()->json();
    expect($again['id'])->toBe($first['id'])->and($first['status'])->toBe('approved');
    expect(inTenant(fn () => AssetRequest::query()->count()))->toBe(1);

    bpSend(['ends_at' => '2026-11-30 10:00'])->assertUnprocessable();
    expect(inTenant(fn () => AssetRequest::query()->count()))->toBe(1);

    $overview = $this->getJson(bpApi('bookings'))->assertOk()->json();
    expect($overview['can'])->toBe(['request' => true, 'desk' => false])
        ->and($overview['requests'][0]['reference'])->toBe($first['reference'])
        ->and($overview['desk'])->toBeNull();
});

test('the desk releases from a scan, the receiver confirms, the desk checks it in', function () {
    $allocation = bpAllocated();

    // The scan shows the booking ready to release, with what to check.
    $scan = $this->getJson(bpApi('assets/scan?code=VEH-01'))->assertOk()->json('booking');
    expect($scan['release']['allocationId'])->toBe($allocation->id)
        ->and($scan['release']['hints']['accessories'])->toBe(['Spare tyre'])
        ->and($scan['checkout'])->toBeNull();
    expect($this->getJson(bpApi('bookings'))->json('desk.ready.0.allocationId'))->toBe($allocation->id);

    // Released twice with one key: one check-out. A missing accessory answer is refused.
    $this->postJson(bpApi("bookings/allocations/{$allocation->id}/checkout"), ['key' => (string) Str::uuid(), 'condition' => 'good'])->assertUnprocessable();
    $body = ['key' => (string) Str::uuid(), 'condition' => 'good', 'accessories' => [['name' => 'Spare tyre', 'present' => true]]];
    $out = $this->postJson(bpApi("bookings/allocations/{$allocation->id}/checkout"), $body)->assertOk()->json();
    $this->postJson(bpApi("bookings/allocations/{$allocation->id}/checkout"), $body)->assertOk()->assertJsonPath('id', $out['id']);
    expect($out['status'])->toBe('pending')->and(inTenant(fn () => AssetCheckout::query()->count()))->toBe(1);

    // Only the receiver confirms; confirming again is the same.
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/confirm"))->assertForbidden();
    bpAs($this->team['writer'], 'logbook_contributor');
    $mine = $this->getJson(bpApi('bookings'))->assertOk()->json('checkouts');
    expect($mine[0]['can']['confirm'])->toBeTrue();
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/confirm"))->assertOk()->assertJsonPath('status', 'out');
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/confirm"))->assertOk()->assertJsonPath('status', 'out');
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/return"), ['key' => (string) Str::uuid(), 'outcome' => 'good', 'condition' => 'good'])->assertForbidden();

    // Someone else does not see the check-out.
    bpAs($this->team['other'], 'logbook_contributor');
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/confirm"))->assertNotFound();

    // Check-in from the scan, safe to resend.
    bpAs($this->team['manager'], 'logbook_manager');
    $scan = $this->getJson(bpApi('assets/scan?code=VEH-01'))->assertOk()->json('booking.checkout');
    expect($scan['can']['receive'])->toBeTrue()->and($scan['accessories'])->toBe(['Spare tyre']);
    $back = ['key' => (string) Str::uuid(), 'outcome' => 'good', 'condition' => 'good', 'accessories' => [['name' => 'Spare tyre', 'present' => true]]];
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/return"), $back)->assertOk()->assertJsonPath('status', 'returned');
    $this->postJson(bpApi("bookings/checkouts/{$out['id']}/return"), $back)->assertOk()->assertJsonPath('status', 'returned');
    expect($this->getJson(bpApi('bookings'))->json('desk.out'))->toBe([]);
});
