<?php

use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\LogResource;

/*
 * ADR-0036 phase 5: the booking report (requests, reservations, usage,
 * returns, availability), its exports, and the dashboard tiles that keep
 * what is out now apart from bookings still to come.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'VEH-01', 'name' => 'Land Cruiser', 'type' => 'Car'])->assertSessionHasNoErrors()->assertRedirect();
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->put(p("resources/categories/{$this->car->category_id}/booking"), ['usage' => 'temporary', 'approval_required' => false])
        ->assertSessionHasNoErrors()->assertRedirect();
});

/** A booking for the writer, allocated; returns the allocation. */
function brBook(string $from, string $to): AssetAllocation
{
    as_(test()->team['writer'], 'logbook_contributor');
    test()->post(p('requests'), ['purpose' => 'Field visit', 'starts_at' => $from, 'ends_at' => $to, 'lines' => [['resource_id' => test()->car->id]], 'submit' => 1])
        ->assertSessionHasNoErrors()->assertRedirect();
    $request = inTenant(fn () => AssetRequest::query()->latest('created_at')->latest('reference')->firstOrFail());
    as_(test()->team['manager'], 'logbook_manager');
    $line = inTenant(fn () => $request->lines()->firstOrFail());
    test()->post(p("requests/{$request->id}/lines/{$line->id}/allocate"), ['resource_ids' => [test()->car->id]])->assertSessionHasNoErrors()->assertRedirect();

    return inTenant(fn () => AssetAllocation::query()->where('request_id', $request->id)->where('status', 'active')->sole());
}

test('the booking report and its exports load', function () {
    $this->get(p('reports/bookings'))->assertOk();
    foreach (['requests', 'reservations', 'usage', 'returns', 'availability'] as $s) {
        $this->get(p("reports/bookings/{$s}.csv"))->assertOk();
    }
    $this->get(p('/'))->assertOk();
});

test('figures: actual against reserved, a late return, and what is booked ahead', function () {
    // Booked 09:00-17:00 (8 h), out 09:00, back 19:00: 10 h actual, 2 h late.
    $a = brBook('2026-12-01 09:00', '2026-12-01 17:00');
    $ahead = brBook('2026-12-03 09:00', '2026-12-03 12:00');
    $this->travelTo('2026-12-01 09:00:00');
    $this->post(p("allocations/{$a->id}/checkout"), ['condition' => 'good'])->assertSessionHasNoErrors()->assertRedirect();
    $c = inTenant(fn () => AssetCheckout::query()->sole());
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("checkouts/{$c->id}/confirm"))->assertSessionHasNoErrors()->assertRedirect();

    // While out and late: the tiles count it, and the booking ahead is separate.
    $this->travelTo('2026-12-01 18:00:00');
    as_($this->team['manager'], 'logbook_manager');
    $this->get(p('/'))->assertOk()->assertInertia(fn ($page) => $page
        ->where('bookings.now.out', 1)->where('bookings.now.overdue', 1)
        ->where('bookings.coming.week', 1)->where('bookings.coming.today', 0));

    $this->travelTo('2026-12-01 19:00:00');
    $this->post(p("checkouts/{$c->id}/receive"), ['outcome' => 'good', 'condition' => 'good'])->assertSessionHasNoErrors()->assertRedirect();

    $this->get(p('reports/bookings?from=2026-12-01&to=2026-12-01'))->assertOk()->assertInertia(fn ($page) => $page
        ->where('report.requests.total', 1)
        ->where('report.usage.reserved', 8)->where('report.usage.actual', 10)
        ->where('report.returns.lateReturned', 1)->where('report.returns.onTime', 0)
        ->where('report.returns.rows.0.lateHours', 2));
    $this->get(p('reports/bookings?from=2026-12-01&to=2026-12-07'))->assertOk()->assertInertia(fn ($page) => $page
        ->where('report.requests.total', 2)->where('report.reservations.future', 1));

    $csv = $this->get(p('reports/bookings/returns.csv?from=2026-12-01&to=2026-12-01'))->assertOk()->streamedContent();
    expect($csv)->toContain('Land Cruiser')->toContain('Returned');
    expect($ahead->status)->toBe('active');
});

test('without Read reports the booking report is closed, and the tiles are hidden', function () {
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('reports/bookings'))->assertForbidden();
    $this->get(p('/'))->assertOk()->assertInertia(fn ($page) => $page->where('bookings', null));
});
