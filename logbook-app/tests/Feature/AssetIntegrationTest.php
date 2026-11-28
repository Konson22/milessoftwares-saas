<?php

use App\Logbook\AssetAvailability;
use App\Logbook\AssetCheckouts;
use App\Logbook\Exceptions;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Person;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use App\Models\User;

/*
 * ADR-0036 phase 4: vehicle booking → trip (licence, own booking), outbound
 * rentals in the shared check-out register, bookings flagged by safety
 * restrictions and maintenance, the asset page's check-outs.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'GEN-01', 'name' => 'Generator', 'type' => 'Diesel generator'])->assertSessionHasNoErrors();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->gen = inTenant(fn () => LogResource::query()->where('code', 'GEN-01')->sole());
    $this->put(p("resources/categories/{$this->car->category_id}/booking"), ['usage' => 'shared', 'approval_required' => false, 'licence_class' => 'B'])
        ->assertSessionHasNoErrors();
});

/** The writer's booking of the car, allocated; returns the allocation. */
function intBook(LogResource $car, string $from = '2026-12-02 08:00', string $to = '2026-12-03 18:00'): AssetAllocation
{
    as_(test()->team['writer'], 'logbook_contributor');
    test()->post(p('requests'), ['purpose' => 'Field visit', 'destination' => 'Yei', 'starts_at' => $from, 'ends_at' => $to,
        'lines' => [['resource_id' => $car->id]], 'submit' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $request = inTenant(fn () => AssetRequest::query()->latest('created_at')->latest('reference')->firstOrFail());
    as_(test()->team['manager'], 'logbook_manager');
    $line = inTenant(fn () => $request->lines()->firstOrFail());
    test()->post(p("requests/{$request->id}/lines/{$line->id}/allocate"), ['resource_ids' => [$car->id]])->assertSessionHasNoErrors()->assertRedirect();

    return inTenant(fn () => AssetAllocation::query()->where('request_id', $request->id)->sole());
}

/** A vehicle movement sheet in a Transport logbook. */
function intSheet(): LogSheet
{
    $logbook = logbook('Transport');
    test()->post(p("logbooks/{$logbook->id}/sheets"), ['name' => 'Vehicle movement', 'code' => 'VM', 'review_required' => false])->assertSessionHasNoErrors();
    $sheet = inTenant(fn () => LogSheet::query()->where('code', 'VM')->sole());
    test()->post(p("sheets/{$sheet->id}/publish"), [
        'fields' => [['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true, 'resource_type' => 'Vehicles']],
        'recording' => ['mode' => 'on_demand', 'subject' => 'vehicle'],
    ])->assertSessionHasNoErrors();

    return $sheet;
}

function intLicence(User $user, string $classes): void
{
    inTenant(fn () => Person::query()->create(['name' => $user->name, 'user_id' => $user->id, 'employment_status' => 'active',
        'licence_classes' => [$classes], 'licence_expires_on' => '2027-12-31']));
}

test('a trip is planned inside a vehicle booking, with the driver licence checked', function () {
    $sheet = intSheet();
    $a = intBook($this->car);
    $url = p("allocations/{$a->id}/trip");

    // The requester drives, but holds no class B licence yet.
    $this->post($url, ['sheet_id' => $sheet->id, 'planned_on' => '2026-12-02'])->assertSessionHasErrors('user_id');
    intLicence($this->team['writer'], 'B');
    // Outside the booking.
    $this->post($url, ['sheet_id' => $sheet->id, 'planned_on' => '2026-12-05'])->assertSessionHasErrors('planned_on');
    // Inside: its own booking does not clash.
    $this->post($url, ['sheet_id' => $sheet->id, 'planned_on' => '2026-12-02', 'planned_time' => '08:30'])->assertSessionHasNoErrors()->assertRedirect();
    $trip = inTenant(fn () => Dispatch::query()->sole());
    expect($trip->asset_allocation_id)->toBe($a->id)->and($trip->user_id)->toBe($this->team['writer']->id)->and($trip->destination)->toBe('Yei');

    // A plain trip on the booked car is still refused (the booking holds it).
    $this->post(p('trips'), ['sheet_id' => $sheet->id, 'resource_id' => $this->car->id, 'user_id' => $this->team['writer']->id, 'planned_on' => '2026-12-03'])
        ->assertSessionHasErrors('resource_id');

    // Taking the car back cancels the planned trip with it.
    $this->post(p("allocations/{$a->id}/release"), ['reason' => 'Car needed for the board'])->assertSessionHasNoErrors()->assertRedirect();
    expect(inTenant(fn () => Dispatch::query()->sole()->status))->toBe('cancelled')
        ->and(inTenant(fn () => AssetReservation::query()->where('source', 'trip')->value('status')))->toBe('cancelled');
});

test('bookings a restriction or blocking maintenance falls on are flagged, kept, and cleared when it is gone', function () {
    $a = intBook($this->car);
    $hold = fn () => inTenant(fn () => AssetReservation::query()->where('source', 'request')->where('source_id', $a->id)->sole());
    expect($hold()->flagged_at)->toBeNull();

    // A critical out-of-service issue.
    $issue = inTenant(fn () => Exceptions::raiseOnAsset($this->car->fresh(), ['title' => 'Brakes failing', 'severity' => 'critical', 'restriction' => 'out_of_service'], $this->team['manager']));
    expect($hold()->flagged_at)->not->toBeNull()->and($hold()->flag_reason)->not->toBeEmpty()->and($hold()->status)->toBe('confirmed');

    // The calendar shows the flag.
    $row = collect($this->get(p('resources/calendar?view=week&date=2026-12-01'))->viewData('page')['props']['assets'])->firstWhere('id', $this->car->id)['holds'];
    expect(collect($row)->firstWhere('kind', 'request')['flag'])->not->toBeNull();

    // Cleared: the next check takes the flag off.
    inTenant(fn () => LogException::query()->whereKey($issue->id)->update(['cleared_at' => now(), 'restriction' => 'none']));
    inTenant(fn () => AssetAvailability::recheckFlagged());
    expect($hold()->flagged_at)->toBeNull();

    // Blocking maintenance planned over the booking flags it too.
    $this->post(p('maintenance'), ['resource_id' => $this->car->id, 'title' => 'Service', 'priority' => 'normal'])->assertSessionHasNoErrors();
    $record = inTenant(fn () => Maintenance::query()->sole());
    $this->post(p("maintenance/{$record->id}/schedule"), ['planned_from' => '2026-12-03 08:00', 'planned_to' => '2026-12-03 12:00', 'blocks_use' => 1])
        ->assertSessionHasNoErrors();
    expect($hold()->flag_reason)->toContain('maintenance');
});

test('outbound rental handovers and returns are in the shared check-out register', function () {
    $name = 'Acme Builders';
    $this->post(p('rental-parties'), ['name' => $name, 'kind' => 'customer'])->assertSessionHasNoErrors();
    $party = inTenant(fn () => RentalParty::query()->where('name', $name)->sole());
    $this->post(p('rentals'), ['direction' => 'outbound', 'party_id' => $party->id, 'resource_ids' => [$this->gen->id],
        'starts_at' => '2026-12-01 07:00', 'ends_at' => '2026-12-04 07:00'])->assertSessionHasNoErrors();
    $deal = inTenant(fn () => RentalAgreement::query()->sole());
    $this->post(p("rentals/{$deal->id}/reserve"))->assertSessionHasNoErrors();
    $item = inTenant(fn () => RentalItem::query()->sole());
    $url = p("rentals/{$deal->id}/items/{$item->id}");

    $this->post("{$url}/handover", ['condition' => 'good', 'reading_measure' => 'hour_meter', 'opening_reading' => '120'])->assertSessionHasNoErrors();
    $c = inTenant(fn () => AssetCheckout::query()->sole());
    expect($c->status)->toBe('out')->and($c->rental_item_id)->toBe($item->id)->and($c->party_name)->toBe($name)
        ->and($c->holder_id)->toBeNull()->and((float) $c->opening_reading)->toBe(120.0);

    // Shown on the check-outs page and the asset page, but checked in on the rental.
    $this->get(p('checkouts'))->assertInertia(fn ($page) => $page->where('checkouts.data.0.holder', $name)
        ->where('checkouts.data.0.rentalId', $deal->id)->where('checkouts.data.0.can.receive', false));

    $this->travelTo('2026-12-03 10:00:00');
    $this->post("{$url}/return", ['condition' => 'fair', 'closing_reading' => '150', 'damage' => ['title' => 'Cracked panel']])->assertSessionHasNoErrors();
    $c = inTenant(fn () => AssetCheckout::query()->sole());
    expect($c->status)->toBe('returned')->and($c->outcome)->toBe('damaged')->and($c->issue_id)->not->toBeNull()
        ->and(inTenant(fn () => AssetCheckouts::lastReading($this->gen->id, 'hour_meter')))->toBe(150.0);
    $this->get(p("resources/{$this->gen->id}"))->assertInertia(fn ($page) => $page->where('availability.checkouts.0.reference', $c->reference));

    // A later hire cannot start below the hours it came back with.
    $this->post(p('rentals'), ['direction' => 'outbound', 'party_id' => $party->id, 'resource_ids' => [$this->gen->id],
        'starts_at' => '2026-12-05 07:00', 'ends_at' => '2026-12-06 07:00'])->assertSessionHasNoErrors();
    $next = inTenant(fn () => RentalAgreement::query()->latest('created_at')->latest('reference')->firstOrFail());
    $this->post(p("rentals/{$next->id}/reserve"))->assertSessionHasNoErrors();
    $this->travelTo('2026-12-05 08:00:00');
    $nextItem = inTenant(fn () => RentalItem::query()->where('agreement_id', $next->id)->sole());
    $this->post(p("rentals/{$next->id}/items/{$nextItem->id}/handover"), ['condition' => 'fair', 'reading_measure' => 'hour_meter', 'opening_reading' => '140'])
        ->assertSessionHasErrors('opening_reading');
});
