<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Notification;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * ADR-0035 R3: return reminders, dashboard tiles, the operational report
 * and the phone API (repeatable writes, conflicts). No amounts anywhere.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'assets_manager');
});

function rentApi(string $path): string
{
    return test()->workspaceUrl('acme', 'api/v1/'.ltrim($path, '/'));
}

function rentPhone(User $user, string $role): void
{
    test()->actingAsAppMember('acme', rolePermissions($role), user: $user);
    Cache::flush();
}

function rentAsset(string $code): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Pickup'])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

/** A reserved outbound agreement. */
function rentDeal(LogResource $asset, string $endsAt, array $extra = []): RentalAgreement
{
    $name = 'Customer '.Str::random(6);
    test()->post(p('rental-parties'), ['name' => $name, 'kind' => 'customer'])->assertSessionHasNoErrors();
    $party = inTenant(fn () => RentalParty::query()->where('name', $name)->sole());
    test()->post(p('rentals'), [
        'direction' => 'outbound', 'party_id' => $party->id, 'resource_ids' => [$asset->id],
        'starts_at' => now()->subHour()->format('Y-m-d\TH:i'), 'ends_at' => $endsAt, ...$extra,
    ])->assertSessionHasNoErrors();
    $deal = inTenant(fn () => RentalAgreement::query()->where('party_id', $party->id)->sole());
    test()->post(p("rentals/{$deal->id}/reserve"))->assertSessionHasNoErrors();

    return $deal->fresh();
}

function rentItem(RentalAgreement $deal): RentalItem
{
    return inTenant(fn () => RentalItem::query()->where('agreement_id', $deal->id)->sole());
}

function rentNotices(string $event): int
{
    return inTenant(fn () => Notification::query()->where('event', $event)->count());
}

it('reminds before, on and after the agreed return, once a day', function () {
    $car = rentAsset('CAR-01');
    $deal = rentDeal($car, now()->addDays(2)->format('Y-m-d\TH:i'));
    expect($deal->remind_days_before)->toBe(2);
    $this->artisan('assets:operations')->assertSuccessful();
    expect(rentNotices('rental.starting'))->toBe(1)->and(rentNotices('rental.upcoming'))->toBe(0);

    $this->post(p("rentals/{$deal->id}/items/".rentItem($deal)->id.'/handover'), ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->artisan('assets:operations')->assertSuccessful();
    $this->artisan('assets:operations')->assertSuccessful();
    expect(rentNotices('rental.upcoming'))->toBe(1);

    $this->travel(2)->days();
    $this->travel(-1)->minutes();
    $this->artisan('assets:operations')->assertSuccessful();
    expect(rentNotices('rental.due'))->toBe(1);

    $this->travel(2)->hours();
    $this->artisan('assets:operations')->assertSuccessful();
    $this->artisan('assets:operations')->assertSuccessful();
    expect(rentNotices('rental.overdue'))->toBe(1);
    $this->travel(1)->days();
    $this->artisan('assets:operations')->assertSuccessful();
    expect(rentNotices('rental.overdue'))->toBe(2);
});

it('sends no upcoming reminder when the agreement asks for none', function () {
    $car = rentAsset('CAR-02');
    $deal = rentDeal($car, now()->addDays(2)->format('Y-m-d\TH:i'), ['remind_days_before' => 0]);
    $this->post(p("rentals/{$deal->id}/items/".rentItem($deal)->id.'/handover'), ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->artisan('assets:operations')->assertSuccessful();
    expect($deal->fresh()->remind_days_before)->toBe(0)->and(rentNotices('rental.upcoming'))->toBe(0);
});

it('lets the phone hand over and take back with repeatable writes and clear conflicts', function () {
    $car = rentAsset('CAR-03');
    $deal = rentDeal($car, now()->addDays(3)->format('Y-m-d\TH:i'));
    $item = rentItem($deal);

    rentPhone($this->team['writer'], 'assets_contributor');
    $this->getJson(rentApi('rentals'))->assertForbidden();

    rentPhone($this->team['other'], 'assets_technician');
    $this->getJson(rentApi('rentals'))->assertOk()
        ->assertJsonPath('data.0.reference', $deal->reference)->assertJsonPath('data.0.items.0.next', 'handover')
        ->assertJsonMissingPath('data.0.items.0.amount');

    $key = (string) Str::uuid();
    $url = rentApi("rentals/{$deal->id}/items/{$item->id}");
    $this->postJson("{$url}/handover", ['key' => $key, 'condition' => 'good', 'reading_measure' => 'odometer', 'opening_reading' => 300])
        ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('items.0.next', 'return');
    // The reply was lost: the same send again changes nothing.
    $this->postJson("{$url}/handover", ['key' => $key, 'condition' => 'poor', 'reading_measure' => 'odometer', 'opening_reading' => 999])
        ->assertOk()->assertJsonPath('items.0.openingReading', '300.00');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'rental.handed_over')->count()))->toBe(1);
    // A different handover of the same asset is a conflict, with the current state.
    $this->postJson("{$url}/handover", ['key' => (string) Str::uuid(), 'condition' => 'good'])
        ->assertStatus(409)->assertJsonPath('code', 'conflict')->assertJsonPath('agreement.status', 'active');

    $this->postJson("{$url}/return", ['key' => (string) Str::uuid(), 'condition' => 'good', 'closing_reading' => 200])
        ->assertUnprocessable()->assertJsonValidationErrors('closing_reading');
    $returnKey = (string) Str::uuid();
    $this->postJson("{$url}/return", ['key' => $returnKey, 'condition' => 'fair', 'closing_reading' => 420])
        ->assertOk()->assertJsonPath('status', 'returned');
    $this->postJson("{$url}/return", ['key' => $returnKey, 'condition' => 'fair', 'closing_reading' => 420])
        ->assertOk()->assertJsonPath('status', 'returned');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'rental.returned')->count()))->toBe(1)
        ->and($item->fresh()->closing_reading)->toBe('420.00');
});

it('shows rental tiles and an operational report without amounts', function () {
    $car = rentAsset('CAR-04');
    $deal = rentDeal($car, now()->addDays(5)->format('Y-m-d\TH:i'));
    $this->post(p("rentals/{$deal->id}/items/".rentItem($deal)->id.'/handover'), ['condition' => 'good'])->assertSessionHasNoErrors();

    $this->get(p('dashboard'))->assertInertia(fn ($page) => $page->where('rentals.hiredOut', 1)->where('rentals.dueSoon', 1)->where('rentals.overdue', 0));
    $response = $this->get(p('reports/rentals'))->assertOk()->assertInertia(fn ($page) => $page->component('reports/rentals')
        ->has('report.register', 1)->where('report.register.0.reference', $deal->reference)->has('report.utilisation', 1));
    $json = json_encode($response->viewData('page')['props']['report']);
    expect($json)->not->toContain('amount')->not->toContain('price')->not->toContain('charge')->not->toContain('deposit');

    as_($this->team['writer'], 'assets_contributor');
    $this->get(p('dashboard'))->assertInertia(fn ($page) => $page->where('rentals', null));
    $this->get(p('reports/rentals'))->assertForbidden();
});
