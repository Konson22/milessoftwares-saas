<?php

use App\Logbook\AssetAvailability;
use App\Logbook\AssetCheckouts;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\ResourceAssignment;

/*
 * ADR-0036 phase 3: release with confirmation, readings against history,
 * accessories, inspections, return outcomes and issues, overdue notices.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    foreach ([['VEH-01', 'Land Cruiser'], ['VEH-02', 'Hilux']] as [$code, $name]) {
        $this->post(p('resources'), ['code' => $code, 'name' => $name, 'type' => 'Car'])->assertSessionHasNoErrors()->assertRedirect();
    }
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->car2 = inTenant(fn () => LogResource::query()->where('code', 'VEH-02')->sole());
    $this->put(p("resources/categories/{$this->car->category_id}/booking"), [
        'usage' => 'temporary', 'approval_required' => false, 'temporary_custody' => true, 'accessories' => ['Spare tyre', 'Jack'],
    ])->assertSessionHasNoErrors()->assertRedirect();
});

/** A booking of the car for the writer, allocated by the manager; returns the allocation. */
function coBook(LogResource $car, string $from = '2026-12-01 09:00', string $to = '2026-12-01 17:00', string $who = 'writer'): AssetAllocation
{
    as_(test()->team[$who], 'logbook_contributor');
    test()->post(p('requests'), ['purpose' => 'Field visit', 'starts_at' => $from, 'ends_at' => $to, 'lines' => [['resource_id' => $car->id]], 'submit' => 1])
        ->assertSessionHasNoErrors()->assertRedirect();
    $request = inTenant(fn () => AssetRequest::query()->latest('created_at')->latest('reference')->firstOrFail());
    as_(test()->team['manager'], 'logbook_manager');
    $line = inTenant(fn () => $request->lines()->firstOrFail());
    test()->post(p("requests/{$request->id}/lines/{$line->id}/allocate"), ['resource_ids' => [$car->id]])->assertSessionHasNoErrors()->assertRedirect();

    return inTenant(fn () => AssetAllocation::query()->where('request_id', $request->id)->where('status', 'active')->sole());
}

function coRelease(AssetAllocation $a, array $extra = [])
{
    as_(test()->team['manager'], 'logbook_manager');

    return test()->post(p("allocations/{$a->id}/checkout"), [
        'condition' => 'good', 'accessories' => [['name' => 'Spare tyre', 'present' => true], ['name' => 'Jack', 'present' => true]], ...$extra,
    ]);
}

function coLatest(): AssetCheckout
{
    return inTenant(fn () => AssetCheckout::query()->latest('released_at')->latest('reference')->firstOrFail());
}

function coHold(AssetAllocation $a): AssetReservation
{
    return inTenant(fn () => AssetReservation::query()->where('source', 'request')->where('source_id', $a->id)->sole());
}

test('custody moves only when the receiver confirms', function () {
    $a = coBook($this->car);
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("allocations/{$a->id}/checkout"), ['condition' => 'good'])->assertForbidden();

    coRelease($a)->assertSessionHasNoErrors()->assertRedirect();
    $c = coLatest();
    expect($c->status)->toBe('pending')->and($c->holder_id)->toBe($this->team['writer']->id)
        ->and(coHold($a)->status)->toBe('confirmed');

    // Only the receiver confirms.
    $this->post(p("checkouts/{$c->id}/confirm"))->assertForbidden();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/confirm"))->assertSessionHasNoErrors()->assertRedirect();
    expect(coLatest()->status)->toBe('out')->and(coHold($a)->status)->toBe('active');

    // Temporary custody: a usage assignment for the days, the permanent custodian untouched.
    inTenant(function () {
        $row = ResourceAssignment::query()->where('log_resource_id', $this->car->id)->where('role', 'operator')->sole();
        expect($row->user_id)->toBe($this->team['writer']->id)->and($row->ends_on->toDateString())->toBe('2026-12-01');
    });

    // Two open check-outs of one asset are refused.
    $other = coBook($this->car, '2026-12-02 09:00', '2026-12-02 12:00', 'other');
    $this->travelTo('2026-12-02 08:00:00');
    coRelease($other)->assertSessionHasErrors('checkout');
});

test('a declined release leaves the booking confirmed and can be released again', function () {
    $a = coBook($this->car);
    coRelease($a)->assertSessionHasNoErrors()->assertRedirect();
    $c = coLatest();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/decline"), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(p("checkouts/{$c->id}/decline"), ['reason' => 'Flat tyre'])->assertSessionHasNoErrors()->assertRedirect();
    expect(coLatest()->status)->toBe('cancelled')->and(coHold($a)->status)->toBe('confirmed');
    coRelease($a)->assertSessionHasNoErrors()->assertRedirect();
    expect(coLatest()->status)->toBe('pending');
});

test('release checks timing, accessories, the required inspection and readings against history', function () {
    $a = coBook($this->car, '2026-12-01 18:00', '2026-12-01 22:00');
    // More than four hours early.
    coRelease($a)->assertSessionHasErrors('checkout');

    $this->travelTo('2026-12-01 15:00:00');
    coRelease($a, ['accessories' => [['name' => 'Spare tyre', 'present' => true]]])->assertSessionHasErrors('accessories');
    coRelease($a, ['condition' => ''])->assertSessionHasErrors('condition');

    // Out and back with odometer readings.
    coRelease($a, ['reading_measure' => 'odometer', 'opening_reading' => 1000, 'holder_id' => $this->team['manager']->id])->assertSessionHasErrors('holder_id');
    coRelease($a, ['reading_measure' => 'odometer', 'opening_reading' => 1000])->assertSessionHasNoErrors()->assertRedirect();
    $c = coLatest();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/confirm"))->assertSessionHasNoErrors()->assertRedirect();
    as_($this->team['manager'], 'logbook_manager');
    $back = ['outcome' => 'good', 'condition' => 'good', 'accessories' => [['name' => 'Spare tyre', 'present' => true], ['name' => 'Jack', 'present' => true]]];
    $this->post(p("checkouts/{$c->id}/receive"), [...$back, 'closing_reading' => 900])->assertSessionHasErrors('closing_reading');
    $this->post(p("checkouts/{$c->id}/receive"), [...$back, 'closing_reading' => 1150])->assertSessionHasNoErrors()->assertRedirect();
    expect(inTenant(fn () => AssetCheckouts::lastReading($this->car->id, 'odometer')))->toBe(1150.0);

    // The next release cannot start below 1150, and the reading is required now the asset has one.
    $next = coBook($this->car, '2026-12-02 08:00', '2026-12-02 12:00', 'other');
    $this->travelTo('2026-12-02 07:00:00');
    coRelease($next)->assertSessionHasErrors('opening_reading');
    coRelease($next, ['reading_measure' => 'odometer', 'opening_reading' => 1100])->assertSessionHasErrors('opening_reading');
    coRelease($next, ['reading_measure' => 'odometer', 'opening_reading' => 1150])->assertSessionHasNoErrors()->assertRedirect();

    // A rule asking for a check-out inspection refuses a release without one.
    as_($this->team['manager'], 'logbook_manager');
    $logbook = logbook('Transport');
    $this->post(p("logbooks/{$logbook->id}/sheets"), ['name' => 'Pre-trip', 'code' => 'PT', 'review_required' => false])->assertSessionHasNoErrors()->assertRedirect();
    $sheet = inTenant(fn () => LogSheet::query()->where('code', 'PT')->sole());
    $this->put(p("resources/{$this->car2->id}/booking"), ['usage' => 'temporary', 'approval_required' => false, 'checkout_sheet_id' => $sheet->id])->assertSessionHasNoErrors()->assertRedirect();
    $third = coBook($this->car2, '2026-12-02 09:00', '2026-12-02 12:00');
    coRelease($third, ['accessories' => []])->assertSessionHasErrors('entry_id');
});

test('returns record the outcome; missing accessories, damage and loss raise issues', function () {
    $a = coBook($this->car);
    coRelease($a)->assertSessionHasNoErrors()->assertRedirect();
    $c = coLatest();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/confirm"));
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/receive"), ['outcome' => 'good', 'condition' => 'good'])->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("checkouts/{$c->id}/receive"), ['outcome' => 'good', 'condition' => 'fair',
        'accessories' => [['name' => 'Spare tyre', 'present' => true], ['name' => 'Jack', 'present' => false]]])->assertSessionHasNoErrors()->assertRedirect();
    $c = coLatest();
    expect($c->status)->toBe('returned')->and($c->outcome)->toBe('incomplete')->and($c->issue_id)->not->toBeNull();
    inTenant(function () use ($c) {
        $issue = LogException::query()->findOrFail($c->issue_id);
        expect($issue->category)->toBe('missing')->and($issue->title)->toContain('Jack')
            ->and(LogResource::query()->findOrFail($this->car->id)->condition)->toBe('fair');
        // The usage assignment ended; the request closed with nothing left.
        expect(ResourceAssignment::query()->where('role', 'operator')->value('ended_at'))->not->toBeNull()
            ->and(AssetRequest::query()->value('status'))->toBe('closed');
    });
    expect(coHold($a)->status)->toBe('completed');

    // Loss: an out-of-service issue, so the asset cannot be booked again until cleared.
    $b = coBook($this->car2, '2026-12-01 10:00', '2026-12-01 16:00');
    coRelease($b)->assertSessionHasNoErrors()->assertRedirect();
    $lost = coLatest();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$lost->id}/confirm"));
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("checkouts/{$lost->id}/receive"), ['outcome' => 'lost'])->assertSessionHasErrors('note');
    $this->post(p("checkouts/{$lost->id}/receive"), ['outcome' => 'lost', 'note' => 'Stolen at the market'])->assertSessionHasNoErrors()->assertRedirect();
    expect(coLatest()->status)->toBe('lost');
    expect(inTenant(fn () => array_column(AssetAvailability::conflicts($this->car2->fresh(), AssetAvailability::moment('2026-12-03 08:00'), AssetAvailability::moment('2026-12-03 10:00'), AssetAvailability::INTERNAL), 'kind')))
        ->toContain('safety');
});

test('overdue check-outs keep the asset, notify once, flag later bookings and escalate after a day', function () {
    $a = coBook($this->car, '2026-12-01 09:00', '2026-12-01 12:00');
    coRelease($a)->assertSessionHasNoErrors()->assertRedirect();
    $c = coLatest();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/confirm"));
    $later = coBook($this->car, '2026-12-01 14:00', '2026-12-01 17:00', 'other');

    $this->travelTo('2026-12-01 13:00:00');
    expect(inTenant(fn () => AssetCheckouts::overdue()))->toBe(1)
        ->and(inTenant(fn () => AssetCheckouts::overdue()))->toBe(0);
    inTenant(function () use ($c, $later) {
        $fresh = AssetCheckout::query()->findOrFail($c->id);
        expect($fresh->overdue_notified_at)->not->toBeNull()->and($fresh->escalated_at)->toBeNull()
            ->and(array_map(fn ($h) => $h->id, AssetCheckouts::affected($fresh)))->toBe([AssetReservation::query()->where('source_id', $later->id)->value('id')])
            // Kept, not cancelled.
            ->and(AssetReservation::query()->where('source_id', $later->id)->value('status'))->toBe('confirmed');
        // The overdue hold blocks any new claim.
        expect(array_column(AssetAvailability::conflicts($this->car->fresh(), AssetAvailability::moment('2026-12-02 08:00'), AssetAvailability::moment('2026-12-02 09:00'), AssetAvailability::INTERNAL), 'kind'))
            ->not->toBe([]);
    });

    $this->travelTo('2026-12-02 13:00:00');
    expect(inTenant(fn () => AssetCheckouts::overdue()))->toBe(1);
    expect(inTenant(fn () => AssetCheckout::query()->findOrFail($c->id)->escalated_at))->not->toBeNull();
});

test('a retried release with the same key does not release twice', function () {
    $a = coBook($this->car);
    coRelease($a, ['key' => 'phone-123'])->assertSessionHasNoErrors()->assertRedirect();
    coRelease($a, ['key' => 'phone-123'])->assertSessionHasNoErrors()->assertRedirect();
    expect(inTenant(fn () => AssetCheckout::query()->count()))->toBe(1);
});

test('the check-outs page lists what is out, and the request page offers the release', function () {
    $a = coBook($this->car);
    $request = inTenant(fn () => AssetRequest::query()->sole());
    $this->get(p("requests/{$request->id}"))->assertOk()->assertInertia(fn ($page) => $page
        ->where('request.allocations.0.hints.accessories', ['Spare tyre', 'Jack'])->where('can.checkout', true));
    coRelease($a)->assertSessionHasNoErrors()->assertRedirect();
    $this->get(p('checkouts?tab=pending'))->assertOk()->assertInertia(fn ($page) => $page
        ->where('counts.pending', 1)->where('checkouts.data.0.asset', 'VEH-01 · Land Cruiser'));
    // The receiver sees their own; someone else sees nothing of it.
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('checkouts?tab=pending'))->assertOk()->assertInertia(fn ($page) => $page->where('checkouts.data.0.can.confirm', true));
    as_($this->team['other'], 'logbook_contributor');
    $this->get(p('checkouts?tab=pending'))->assertOk()->assertInertia(fn ($page) => $page->where('counts.pending', 0));
    $this->post(p('checkouts/'.coLatest()->id.'/confirm'))->assertNotFound();
});
