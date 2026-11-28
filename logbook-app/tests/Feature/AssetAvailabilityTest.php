<?php

use App\Logbook\AssetAvailability;
use App\Logbook\Exceptions;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\BookingPolicy;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Person;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalParty;
use App\Logbook\Models\ResourceCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * ADR-0036 phase 1: one availability service over every hold (rentals,
 * trips, internal bookings), safety restrictions, blocking maintenance and
 * hire-in windows; booking rules per category and asset; the backfill.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'GEN-01', 'name' => 'Generator', 'type' => 'Diesel generator'])->assertSessionHasNoErrors();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->gen = inTenant(fn () => LogResource::query()->where('code', 'GEN-01')->sole());
});

/** Why the asset cannot be used for a purpose over a local period. */
function availWhy(LogResource $asset, string $from, string $to, string $purpose = AssetAvailability::INTERNAL): array
{
    return inTenant(fn () => array_column(AssetAvailability::conflicts(
        $asset->fresh(), AssetAvailability::moment($from), AssetAvailability::moment($to), $purpose,
    ), 'kind'));
}

/** A rental agreement, reserved unless told otherwise. */
function availDeal(LogResource $asset, string $direction, string $from, string $to, bool $reserve = true)
{
    $name = 'Party '.Str::random(6);
    test()->post(p('rental-parties'), ['name' => $name, 'kind' => $direction === 'outbound' ? 'customer' : 'provider'])->assertSessionHasNoErrors();
    $party = inTenant(fn () => RentalParty::query()->where('name', $name)->sole());
    test()->post(p('rentals'), ['direction' => $direction, 'party_id' => $party->id, 'resource_ids' => [$asset->id], 'starts_at' => $from, 'ends_at' => $to])
        ->assertSessionHasNoErrors();
    $deal = inTenant(fn () => RentalAgreement::query()->where('party_id', $party->id)->sole());

    return $reserve ? test()->post(p("rentals/{$deal->id}/reserve")) : $deal;
}

/** The first error on the field contains the text. */
function availError($response, string $field, string $needle): void
{
    $response->assertSessionHasErrors($field);
    expect(session('errors')->first($field))->toContain($needle);
}

function availHold(string $source): ?AssetReservation
{
    return inTenant(fn () => AssetReservation::query()->where('source', $source)->latest('created_at')->first());
}

/** A vehicle movement sheet the writer records trips on. */
function availSheet(): LogSheet
{
    $logbook = logbook('Transport');
    test()->post(p("logbooks/{$logbook->id}/sheets"), ['name' => 'Vehicle movement', 'code' => 'VM', 'review_required' => false])->assertSessionHasNoErrors();
    $sheet = inTenant(fn () => LogSheet::query()->where('code', 'VM')->sole());
    test()->post(p("sheets/{$sheet->id}/publish"), [
        'fields' => [['name' => 'vehicle', 'label' => 'Vehicle', 'type' => 'resource', 'required' => true, 'resource_type' => 'Vehicles']],
        'recording' => ['mode' => 'on_demand', 'subject' => 'vehicle', 'assigned_only' => true],
    ])->assertSessionHasNoErrors();

    return $sheet;
}

function availTrip(LogSheet $sheet, LogResource $car, string $day, ?string $time = null)
{
    return test()->post(p('trips'), [
        'sheet_id' => $sheet->id, 'resource_id' => $car->id, 'user_id' => test()->team['writer']->id,
        'planned_on' => $day, 'planned_time' => $time, 'purpose' => 'Field visit',
    ]);
}

it('keeps a hold for each reserved rental item and frees it on cancel', function () {
    availDeal($this->car, 'outbound', '2026-12-03T09:00', '2026-12-05T17:00')->assertSessionHasNoErrors();
    $hold = availHold('rental');
    expect($hold->status)->toBe('confirmed')->and($hold->exclusive)->toBeTrue()
        ->and(availWhy($this->car, '2026-12-04 10:00', '2026-12-04 12:00'))->toBe(['rental'])
        // Half-open: ending as it starts, or starting as it ends, does not meet.
        ->and(availWhy($this->car, '2026-12-02 09:00', '2026-12-03 09:00'))->toBe([])
        ->and(availWhy($this->car, '2026-12-05 17:00', '2026-12-06 09:00'))->toBe([]);

    // A second hire over part of it is refused by the same service.
    availDeal($this->car, 'outbound', '2026-12-05T08:00', '2026-12-06T08:00')->assertSessionHasErrors('resource_ids');

    $deal = inTenant(fn () => RentalAgreement::query()->where('status', 'reserved')->sole());
    $this->post(p("rentals/{$deal->id}/cancel"), ['cancelled_reason' => 'Customer withdrew'])->assertSessionHasNoErrors();
    expect($hold->fresh()->status)->toBe('cancelled')
        ->and(availWhy($this->car, '2026-12-04 10:00', '2026-12-04 12:00'))->toBe([]);
});

it('follows the hire through handover, extension and return', function () {
    availDeal($this->car, 'outbound', '2026-12-01T07:00', '2026-12-02T17:00')->assertSessionHasNoErrors();
    $deal = inTenant(fn () => RentalAgreement::query()->sole());
    $item = $deal->items()->sole();
    $this->post(p("rentals/{$deal->id}/items/{$item->id}/handover"), ['condition' => 'good'])->assertSessionHasNoErrors();
    expect(availHold('rental')->status)->toBe('active');

    $this->post(p("rentals/{$deal->id}/extend"), ['new_ends_at' => '2026-12-03T17:00', 'reason' => 'Longer job'])->assertSessionHasNoErrors();
    expect(availHold('rental')->ends_at->toIso8601String())->toBe(AssetAvailability::moment('2026-12-03 17:00')->toIso8601String());

    // Not back by the agreed return: it still holds the asset now (overdue never frees it).
    $this->travelTo('2026-12-04 08:00:00');
    expect(availWhy($this->car, '2026-12-04 08:30', '2026-12-04 09:00'))->toBe(['rental'])
        ->and(availWhy($this->car, '2026-12-20 08:00', '2026-12-21 08:00', AssetAvailability::TRIP))->toBe(['rental']);

    $this->post(p("rentals/{$deal->id}/items/{$item->id}/return"), ['condition' => 'good'])->assertSessionHasNoErrors();
    expect(availHold('rental')->status)->toBe('completed')
        ->and(availWhy($this->car, '2026-12-04 08:30', '2026-12-04 09:00'))->toBe([]);
});

it('puts trips on the shared holds: several a day, but never over a hire', function () {
    $sheet = availSheet();
    availTrip($sheet, $this->car, '2026-12-02', '09:00')->assertSessionHasNoErrors();
    availTrip($sheet, $this->car, '2026-12-02', '15:00')->assertSessionHasNoErrors();
    expect(inTenant(fn () => AssetReservation::query()->where('source', 'trip')->where('status', 'confirmed')->count()))->toBe(2);

    // An outbound hire over that day is refused, naming the trip.
    availError(availDeal($this->car, 'outbound', '2026-12-02T12:00', '2026-12-02T18:00'), 'resource_ids', 'Planned on a vehicle trip');
    // A trip on a day the vehicle is hired out is refused.
    availDeal($this->car, 'outbound', '2026-12-04T00:00', '2026-12-06T00:00')->assertSessionHasNoErrors();
    availError(availTrip($sheet, $this->car, '2026-12-05'), 'resource_id', 'Hired out');

    $trip = inTenant(fn () => Dispatch::query()->orderBy('planned_time')->first());
    $this->post(p("trips/{$trip->id}/cancel"), ['reason' => 'Rain'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => AssetReservation::query()->where('source_id', $trip->id)->value('status')))->toBe('cancelled');
});

it('lets safety restrictions and blocking maintenance stop bookings', function () {
    $sheet = availSheet();
    // A restriction that is not critical leaves it usable.
    inTenant(fn () => Exceptions::raiseOnAsset($this->car->fresh(), ['title' => 'Wiper worn', 'severity' => 'low', 'restriction' => 'restricted'], $this->team['manager']));
    expect(availWhy($this->car, '2026-12-02 09:00', '2026-12-02 10:00'))->toBe([]);
    // Out of service until cleared: no trip, no booking, no hire, whatever the date.
    $issue = inTenant(fn () => Exceptions::raiseOnAsset($this->car->fresh(), ['title' => 'Brakes failed', 'severity' => 'high', 'restriction' => 'out_of_service'], $this->team['manager']));
    availError(availTrip($sheet, $this->car, '2026-12-10'), 'resource_id', 'Out of service until cleared');
    expect(availWhy($this->car, '2027-01-10 09:00', '2027-01-10 10:00', AssetAvailability::OUTBOUND))->toContain('safety');
    // Periods already over are not refused for it.
    expect(availWhy($this->car, '2026-11-20 09:00', '2026-11-20 10:00'))->toBe([]);
    inTenant(fn () => $issue->forceFill(['cleared_at' => now()])->save());
    expect(availWhy($this->car, '2026-12-10 09:00', '2026-12-10 10:00'))->toBe([]);

    // Planned maintenance blocks its period only when marked so.
    $this->post(p('maintenance'), ['resource_id' => $this->gen->id, 'title' => 'Overhaul'])->assertSessionHasNoErrors();
    $work = inTenant(fn () => Maintenance::query()->sole());
    availDeal($this->gen, 'outbound', '2026-12-08T08:00', '2026-12-08T18:00')->assertSessionHasNoErrors();
    $this->post(p("maintenance/{$work->id}/schedule"), ['planned_from' => '2026-12-07T08:00', 'planned_to' => '2026-12-09T17:00', 'blocks_use' => false])
        ->assertSessionHasNoErrors();
    expect(availWhy($this->gen, '2026-12-07 09:00', '2026-12-07 10:00'))->toBe([]);

    $this->post(p("maintenance/{$work->id}/schedule"), ['planned_from' => '2026-12-07T08:00', 'planned_to' => '2026-12-09T17:00', 'blocks_use' => true])
        ->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $m) => str_contains($m, 'falls on 1 booking'));
    expect(availWhy($this->gen, '2026-12-07 09:00', '2026-12-07 10:00'))->toBe(['maintenance'])
        // The hire already made is listed, never cancelled.
        ->and(availHold('rental')->status)->toBe('confirmed')
        ->and(inTenant(fn () => AuditEvent::query()->where('action', 'maintenance.scheduled')->count()))->toBe(2);

    // Only maintenance approvers plan downtime: a contributor does not even find the record.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("maintenance/{$work->id}/schedule"), ['planned_from' => '', 'planned_to' => ''])->assertNotFound();
    expect(inTenant(fn () => $work->fresh()->blocks_use))->toBeTrue();
});

it('uses a hired-in asset only within its hire, and never hires it out again', function () {
    availDeal($this->gen, 'inbound', '2026-12-02T08:00', '2026-12-20T17:00')->assertSessionHasNoErrors();
    expect(availHold('rental')->exclusive)->toBeFalse()
        ->and(availWhy($this->gen, '2026-12-05 08:00', '2026-12-06 08:00'))->toBe([])
        ->and(availWhy($this->gen, '2026-12-19 08:00', '2026-12-22 08:00'))->toBe(['rental'])
        ->and(availWhy($this->gen, '2026-12-05 08:00', '2026-12-06 08:00', AssetAvailability::OUTBOUND))->toContain('rental');
    // Hiring it in again over the same time is refused.
    availDeal($this->gen, 'inbound', '2026-12-10T08:00', '2026-12-25T17:00')->assertSessionHasErrors('resource_ids');
});

it('never books disposed, retired or inactive assets', function () {
    inTenant(fn () => $this->gen->forceFill(['lifecycle_stage' => 'retired'])->save());
    expect(availWhy($this->gen, '2026-12-05 08:00', '2026-12-06 08:00'))->toBe(['lifecycle']);
    inTenant(fn () => $this->car->forceFill(['operational_status' => 'inactive'])->save());
    expect(availWhy($this->car, '2026-12-05 08:00', '2026-12-06 08:00', AssetAvailability::TRIP))->toBe(['lifecycle']);
});

it('expires tentative holds and refuses periods that end before they start', function () {
    $hold = inTenant(fn () => AssetAvailability::hold($this->car->id, 'manual', null, [
        'status' => 'tentative', 'hold_until' => now()->addHour(), 'exclusive' => true,
        'starts_at' => AssetAvailability::moment('2026-12-05 08:00'), 'ends_at' => AssetAvailability::moment('2026-12-05 12:00'),
    ]));
    expect(availWhy($this->car, '2026-12-05 09:00', '2026-12-05 10:00'))->toBe(['manual']);
    $this->travel(2)->hours();
    expect(availWhy($this->car, '2026-12-05 09:00', '2026-12-05 10:00'))->toBe([]);
    $this->artisan('logbook:operations')->assertSuccessful();
    expect($hold->fresh()->status)->toBe('expired');

    expect(fn () => inTenant(fn () => DB::transaction(fn () => AssetAvailability::claim([$this->car->id], now()->addHour()->toImmutable(), now()->toImmutable(), AssetAvailability::INTERNAL))))
        ->toThrow(ValidationException::class);
});

it('sets booking rules per category with asset overrides, for those allowed', function () {
    $vehicles = inTenant(fn () => ResourceCategory::query()->where('key', 'vehicles')->sole());
    $this->get(p('resources/booking-rules'))->assertOk()->assertInertia(fn ($page) => $page->component('resources/booking'));
    $this->put(p("resources/categories/{$vehicles->id}/booking"), ['usage' => 'internal', 'min_minutes' => 120, 'max_minutes' => 60])
        ->assertSessionHasErrors('max_minutes');
    $this->put(p("resources/categories/{$vehicles->id}/booking"), [
        'usage' => 'internal', 'approval_required' => true, 'max_minutes' => 4320, 'accessories' => ['Spare tyre', 'Jack', ' '], 'licence_class' => 'B',
        'roles' => ['logbook_driver'],
    ])->assertSessionHasNoErrors();
    $policy = inTenant(fn () => BookingPolicy::query()->where('category_id', $vehicles->id)->sole());
    expect($policy->accessories)->toBe(['Spare tyre', 'Jack'])->and($policy->roles)->toBe(['logbook_driver']);
    $this->put(p("resources/categories/{$vehicles->id}/booking"), ['usage' => 'internal', 'roles' => ['made_up']])->assertSessionHasErrors('roles');

    // The category rule says internal only: hiring the car out is refused.
    availError(availDeal($this->car, 'outbound', '2026-12-05T08:00', '2026-12-06T08:00'), 'resource_ids', 'booking policy');
    // An asset's own rule wins; removing it falls back to the category.
    $this->put(p("resources/{$this->car->id}/booking"), ['usage' => 'both'])->assertSessionHasNoErrors();
    expect(availWhy($this->car, '2026-12-05 08:00', '2026-12-06 08:00', AssetAvailability::OUTBOUND))->toBe([]);
    $this->delete(p("resources/{$this->car->id}/booking"))->assertSessionHasNoErrors();
    expect(availWhy($this->car, '2026-12-05 08:00', '2026-12-06 08:00', AssetAvailability::OUTBOUND))->toBe(['policy'])
        // Assets with no rule behave as before.
        ->and(availWhy($this->gen, '2026-12-05 08:00', '2026-12-06 08:00', AssetAvailability::OUTBOUND))->toBe([])
        ->and(inTenant(fn () => AuditEvent::query()->where('action', 'like', 'booking_policy.%')->pluck('action')->all()))
        ->toBe(['booking_policy.set', 'booking_policy.set', 'booking_policy.removed']);

    // Rules are set by managers only; viewers see the asset's Bookings tab, contributors do not.
    as_($this->team['viewer'], 'logbook_viewer');
    $this->get(p('resources/booking-rules'))->assertForbidden();
    $this->put(p("resources/categories/{$vehicles->id}/booking"), ['usage' => 'both'])->assertForbidden();
    $this->get(p("resources/{$this->car->id}"))->assertInertia(fn ($page) => $page->where('availability.rule.from', 'category')
        ->where('availability.canConfigure', false)->where('availability.options', null));
    // Contributors request assets (catalog 1.8.0), so they see availability but not the rule's settings.
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("resources/{$this->car->id}"))->assertInertia(fn ($page) => $page->where('availability.canConfigure', false)->where('availability.options', null));
    $this->getJson(p("resources/{$this->car->id}/availability"))->assertOk();
});

it('hides the details of other people’s holds from plain viewers', function () {
    availDeal($this->car, 'outbound', '2026-12-03T09:00', '2026-12-05T17:00')->assertSessionHasNoErrors();
    $this->getJson(p("resources/{$this->car->id}/availability?from=2026-12-01&to=2026-12-10"))->assertOk()
        ->assertJsonPath('holds.0.kind', 'rental')->assertJsonPath('holds.0.label', 'Rental');
    as_($this->team['viewer'], 'logbook_viewer');
    $this->getJson(p("resources/{$this->car->id}/availability?from=2026-12-01&to=2026-12-10"))->assertOk()
        ->assertJsonPath('holds.0.kind', 'busy')->assertJsonPath('holds.0.label', 'Not available')->assertJsonPath('holds.0.reference', null);
    $this->getJson(p("resources/{$this->car->id}/availability?from=2026-12-01&to=2027-06-01"))->assertStatus(422);
});

it('records driving licences on people', function () {
    $person = inTenant(fn () => Person::query()->create(['name' => 'Daniel Driver', 'employment_status' => 'active']));
    $this->put(p("people/profiles/{$person->id}"), [
        'name' => 'Daniel Driver', 'employment_status' => 'active', 'licence_classes' => 'b, c1 ,B', 'licence_expires_on' => '2026-12-31',
    ])->assertSessionHasNoErrors();
    $person = inTenant(fn () => $person->fresh());
    expect($person->licence_classes)->toBe(['B', 'C1'])
        ->and($person->licensedFor('c1', '2026-12-31'))->toBeTrue()
        ->and($person->licensedFor('C1', '2027-01-01'))->toBeFalse()
        ->and($person->licensedFor('D', '2026-12-05'))->toBeFalse()
        ->and(inTenant(fn () => AuditEvent::query()->where('action', 'person.licence_changed')->count()))->toBe(1);
});

it('backfills holds for rentals and trips made before, once', function () {
    $sheet = availSheet();
    availTrip($sheet, $this->car, '2026-12-02', '09:00')->assertSessionHasNoErrors();
    availDeal($this->gen, 'outbound', '2026-12-03T09:00', '2026-12-05T17:00')->assertSessionHasNoErrors();
    availDeal($this->gen, 'outbound', '2026-12-10T09:00', '2026-12-11T17:00', false);
    $before = inTenant(fn () => AssetReservation::query()->orderBy('source')->get(['source', 'source_id', 'status', 'exclusive', 'starts_at', 'ends_at'])->toArray());
    inTenant(fn () => AssetReservation::query()->delete());

    $migration = require database_path('migrations/2026_11_28_700100_backfill_asset_holds.php');
    $migration->up();
    $migration->up();
    $after = inTenant(fn () => AssetReservation::query()->orderBy('source')->get(['source', 'source_id', 'status', 'exclusive', 'starts_at', 'ends_at'])->toArray());
    // The draft holds nothing; the rental and the trip come back as they were.
    expect($after)->toHaveCount(2)->and($after)->toEqual($before);
    expect(CarbonImmutable::parse($after[1]['starts_at'])->toIso8601String())->toBe(AssetAvailability::moment('2026-12-02 09:00')->toIso8601String());
});
