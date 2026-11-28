<?php

use App\Logbook\AssetRequests;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ReservationExtension;
use Carbon\CarbonImmutable;

/*
 * ADR-0036 phase 2: requests, approval, allocation through the one
 * availability service, replacement, extensions, closing, visibility.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    foreach ([['VEH-01', 'Land Cruiser'], ['VEH-02', 'Hilux'], ['VEH-03', 'Prado']] as [$code, $name]) {
        $this->post(p('resources'), ['code' => $code, 'name' => $name, 'type' => 'Car'])->assertSessionHasNoErrors()->assertRedirect();
    }
    $this->car = inTenant(fn () => LogResource::query()->where('code', 'VEH-01')->sole());
    $this->car2 = inTenant(fn () => LogResource::query()->where('code', 'VEH-02')->sole());
    $this->car3 = inTenant(fn () => LogResource::query()->where('code', 'VEH-03')->sole());
    reqRule($this->car->category_id, ['usage' => 'shared', 'approval_required' => true]);
});

/** Sets the category's booking rule (as the manager). */
function reqRule(?string $categoryId, array $rule): void
{
    as_(test()->team['manager'], 'logbook_manager');
    test()->put(p("resources/categories/{$categoryId}/booking"), $rule)->assertSessionHasNoErrors()->assertRedirect();
}

/** Asks for assets as someone and returns the request. */
function reqAsk(string $who, string $role, array $lines, string $from = '2026-12-03 08:00', string $to = '2026-12-03 17:00', bool $submit = true): AssetRequest
{
    as_(test()->team[$who], $role);
    test()->post(p('requests'), ['purpose' => 'Field visit', 'starts_at' => $from, 'ends_at' => $to, 'lines' => $lines, 'submit' => $submit ? 1 : 0])
        ->assertSessionHasNoErrors()->assertRedirect();

    return inTenant(fn () => AssetRequest::query()->latest('created_at')->latest('reference')->firstOrFail());
}

function reqFresh(AssetRequest $r): AssetRequest
{
    return inTenant(fn () => AssetRequest::query()->findOrFail($r->id));
}

function reqLine(AssetRequest $r): string
{
    return inTenant(fn () => (string) $r->lines()->firstOrFail()->id);
}

test('a request is approved by someone else and allocated as an exclusive hold', function () {
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    expect(reqFresh($r)->status)->toBe('submitted');

    // The requester does not approve.
    $this->post(p("requests/{$r->id}/approve"))->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/approve"), ['reason' => 'Fine'])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('approved');

    $this->post(p("requests/{$r->id}/lines/".reqLine($r).'/allocate'), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('allocated');
    $hold = inTenant(fn () => AssetReservation::query()->where('source', 'request')->sole());
    expect($hold->status)->toBe('confirmed')->and($hold->exclusive)->toBeTrue()
        ->and($hold->for_user_id)->toBe($this->team['writer']->id);
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'request.allocated')->exists()))->toBeTrue();

    // The same car cannot be given to an overlapping request.
    $other = reqAsk('other', 'logbook_contributor', [['resource_id' => $this->car->id]], '2026-12-03 12:00', '2026-12-03 20:00');
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$other->id}/approve"))->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("requests/{$other->id}/lines/".reqLine($other).'/allocate'), ['resource_ids' => [$this->car->id]])
        ->assertSessionHasErrors('resource_ids');
    expect(reqFresh($other)->status)->toBe('approved');
});

test('nobody decides their own request, and a rejection needs a reason', function () {
    $own = reqAsk('manager', 'logbook_manager', [['resource_id' => $this->car->id]]);
    $this->post(p("requests/{$own->id}/approve"))->assertSessionHasErrors('reason');
    expect(reqFresh($own)->status)->toBe('submitted');

    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car2->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/reject"), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(p("requests/{$r->id}/reject"), ['reason' => 'Use the bus'])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('rejected')->and(reqFresh($r)->decision_note)->toBe('Use the bus');
});

test('more information goes back to the requester, who changes and resends it', function () {
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/info"), ['reason' => 'Which village?'])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('needs_info');

    as_($this->team['writer'], 'logbook_contributor');
    $this->put(p("requests/{$r->id}"), [
        'purpose' => 'Field visit to Juba North', 'starts_at' => '2026-12-03 08:00', 'ends_at' => '2026-12-03 17:00',
        'lines' => [['resource_id' => $this->car->id]], 'submit' => 1, 'answer' => 'Juba North', 'revision' => reqFresh($r)->revision,
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('submitted')->and(reqFresh($r)->purpose)->toBe('Field visit to Juba North');
});

test('booking rules decide what can be asked for and when approval is needed', function () {
    // No approval needed: approved on submission.
    reqRule($this->car->category_id, ['usage' => 'shared', 'approval_required' => false, 'max_minutes' => 600]);
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    expect(reqFresh($r)->status)->toBe('approved');

    // Longer than the rule allows.
    $long = $this->post(p('requests'), ['purpose' => 'Long trip', 'starts_at' => '2026-12-04 08:00', 'ends_at' => '2026-12-05 08:00',
        'lines' => [['resource_id' => $this->car->id]], 'submit' => 1]);
    reqError($long, 'lines', 'at most 10 hours');

    // Not booked at all.
    reqRule($this->car->category_id, ['usage' => 'permanent']);
    as_($this->team['writer'], 'logbook_contributor');
    $none = $this->post(p('requests'), ['purpose' => 'Trip', 'starts_at' => '2026-12-06 08:00', 'ends_at' => '2026-12-06 12:00',
        'lines' => [['resource_id' => $this->car->id]], 'submit' => 1]);
    reqError($none, 'lines', 'Permanently');
});

function reqError($response, string $field, string $needle): void
{
    $response->assertSessionHasErrors($field);
    expect(session('errors')->first($field))->toContain($needle);
}

test('a kind-of-asset line is allocated in parts, replaced and taken back with reasons kept', function () {
    $r = reqAsk('writer', 'logbook_contributor', [['category_id' => $this->car->category_id, 'quantity' => 2]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/approve"))->assertSessionHasNoErrors()->assertRedirect();
    $line = reqLine($r);

    $this->post(p("requests/{$r->id}/lines/{$line}/allocate"), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('partially_allocated');
    // More than asked for is refused.
    $this->post(p("requests/{$r->id}/lines/{$line}/allocate"), ['resource_ids' => [$this->car2->id, $this->car3->id]])->assertSessionHasErrors('resource_ids');
    $this->post(p("requests/{$r->id}/lines/{$line}/allocate"), ['resource_ids' => [$this->car2->id]])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('allocated');

    $first = inTenant(fn () => AssetAllocation::query()->where('log_resource_id', $this->car->id)->sole());
    $this->post(p("allocations/{$first->id}/replace"), ['resource_id' => $this->car3->id, 'reason' => 'Brakes due'])->assertSessionHasNoErrors()->assertRedirect();
    inTenant(function () use ($first) {
        expect(AssetAllocation::query()->findOrFail($first->id)->status)->toBe('replaced')
            ->and(AssetReservation::query()->where('source_id', $first->id)->value('status'))->toBe('cancelled')
            ->and(AssetAllocation::query()->where('replaces_id', $first->id)->value('log_resource_id'))->toBe($this->car3->id);
    });
    expect(reqFresh($r)->status)->toBe('allocated');

    $second = inTenant(fn () => AssetAllocation::query()->where('log_resource_id', $this->car2->id)->sole());
    $this->post(p("allocations/{$second->id}/release"), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(p("allocations/{$second->id}/release"), ['reason' => 'Needed elsewhere'])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('partially_allocated');
});

test('an extension moves the hold only once approved, and only when free', function () {
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/approve"))->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("requests/{$r->id}/lines/".reqLine($r).'/allocate'), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    $allocation = inTenant(fn () => AssetAllocation::query()->sole());

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("allocations/{$allocation->id}/extend"), ['requested_ends_at' => '2026-12-03 20:00', 'reason' => 'Late return'])->assertSessionHasNoErrors()->assertRedirect();
    // One waiting at a time.
    $this->post(p("allocations/{$allocation->id}/extend"), ['requested_ends_at' => '2026-12-03 21:00', 'reason' => 'Later'])->assertSessionHasErrors('requested_ends_at');
    $hold = fn () => inTenant(fn () => AssetReservation::query()->where('source', 'request')->where('source_id', $allocation->id)->sole());
    expect($hold()->ends_at->toIso8601String())->toBe(CarbonImmutable::parse('2026-12-03 17:00', 'UTC')->toIso8601String());

    $extension = inTenant(fn () => ReservationExtension::query()->sole());
    // The requester does not decide it.
    $this->post(p("extensions/{$extension->id}/decide"), ['approve' => 1])->assertForbidden();

    // Another booking takes the car from 19:00: the extension is refused as not free.
    $other = reqAsk('other', 'logbook_contributor', [['resource_id' => $this->car->id]], '2026-12-03 19:00', '2026-12-03 23:00');
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$other->id}/approve"))->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("requests/{$other->id}/lines/".reqLine($other).'/allocate'), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("extensions/{$extension->id}/decide"), ['approve' => 1])->assertSessionHasErrors('extension');

    // Shorter, free: approved, and the hold moves.
    inTenant(fn () => ReservationExtension::query()->whereKey($extension->id)->update(['requested_ends_at' => '2026-12-03 18:30:00']));
    $this->post(p("extensions/{$extension->id}/decide"), ['approve' => 1])->assertSessionHasNoErrors()->assertRedirect();
    expect($hold()->ends_at->format('H:i'))->toBe('18:30');
});

test('cancelling releases the holds; holds past their end complete or expire and the request closes', function () {
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/approve"))->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("requests/{$r->id}/lines/".reqLine($r).'/allocate'), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("requests/{$r->id}/cancel"), ['reason' => 'Trip postponed'])->assertSessionHasNoErrors()->assertRedirect();
    expect(reqFresh($r)->status)->toBe('cancelled')
        ->and(inTenant(fn () => AssetReservation::query()->where('source', 'request')->value('status')))->toBe('cancelled');

    // A car needs a check-out (temporary custody): unused, it expires. A room-like rule completes.
    reqRule($this->car->category_id, ['usage' => 'shared', 'approval_required' => false, 'temporary_custody' => true]);
    $handed = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$handed->id}/lines/".reqLine($handed).'/allocate'), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    $this->put(p("resources/{$this->car2->id}/booking"), ['usage' => 'shared', 'approval_required' => false])->assertSessionHasNoErrors()->assertRedirect();
    $room = reqAsk('other', 'logbook_contributor', [['resource_id' => $this->car2->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$room->id}/lines/".reqLine($room).'/allocate'), ['resource_ids' => [$this->car2->id]])->assertSessionHasNoErrors()->assertRedirect();

    $this->travelTo('2026-12-04 08:00:00');
    expect(inTenant(fn () => AssetRequests::sweep()))->toBe(2);
    inTenant(function () {
        expect(AssetReservation::query()->where('log_resource_id', $this->car->id)->where('status', 'expired')->exists())->toBeTrue()
            ->and(AssetReservation::query()->where('log_resource_id', $this->car2->id)->value('status'))->toBe('completed');
    });
    expect(reqFresh($handed)->status)->toBe('closed')->and(reqFresh($room)->status)->toBe('closed');
});

test('an operator must hold the licence class the rule asks for', function () {
    reqRule($this->car->category_id, ['usage' => 'shared', 'approval_required' => false, 'licence_class' => 'C']);
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    as_($this->team['manager'], 'logbook_manager');
    $url = p("requests/{$r->id}/lines/".reqLine($r).'/allocate');
    $this->post($url, ['resource_ids' => [$this->car->id], 'operator_id' => $this->team['other']->id])->assertSessionHasErrors('operator_id');

    inTenant(fn () => Person::query()->create(['name' => 'Other', 'user_id' => $this->team['other']->id, 'employment_status' => 'active',
        'licence_classes' => ['C'], 'licence_expires_on' => '2027-06-30']));
    $this->post($url, ['resource_ids' => [$this->car->id], 'operator_id' => $this->team['other']->id])->assertSessionHasNoErrors()->assertRedirect();
    expect(inTenant(fn () => AssetReservation::query()->where('source', 'request')->value('operator_id')))->toBe($this->team['other']->id);
});

test('requests stay with those who may see them, and the calendar hides others\' details', function () {
    $r = reqAsk('writer', 'logbook_contributor', [['resource_id' => $this->car->id]]);
    as_($this->team['other'], 'logbook_contributor');
    $this->get(p("requests/{$r->id}"))->assertNotFound();
    $this->post(p("requests/{$r->id}/cancel"), ['reason' => 'x'])->assertNotFound();
    as_($this->team['viewer'], 'logbook_viewer');
    $this->post(p('requests'), ['purpose' => 'x'])->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("requests/{$r->id}/approve"))->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("requests/{$r->id}/lines/".reqLine($r).'/allocate'), ['resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();

    $hold = fn ($page) => collect($page->viewData('page')['props']['assets'])->firstWhere('id', $this->car->id)['holds'][0];
    $full = $hold($this->get(p('resources/calendar?view=week&date=2026-12-01'))->assertOk());
    expect($full['kind'])->toBe('request')->and($full['reference'])->not->toBeNull()->and($full)->not->toHaveKey('forUserId');

    as_($this->team['viewer'], 'logbook_viewer');
    $hidden = $hold($this->get(p('resources/calendar?view=week&date=2026-12-01'))->assertOk());
    expect($hidden['kind'])->toBe('busy')->and($hidden['reference'])->toBeNull()->and($hidden['link'])->toBeNull();

    as_($this->team['writer'], 'logbook_contributor');
    expect($hold($this->get(p('resources/calendar?view=week&date=2026-12-01'))->assertOk())['kind'])->toBe('request');
});

test('an allocator books directly with the same checks', function () {
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('requests'), ['direct' => 1, 'purpose' => 'Board visit', 'starts_at' => '2026-12-05 08:00', 'ends_at' => '2026-12-05 18:00',
        'resource_ids' => [$this->car->id]])->assertSessionHasNoErrors()->assertRedirect();
    $r = inTenant(fn () => AssetRequest::query()->sole());
    expect($r->status)->toBe('allocated');

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('requests'), ['direct' => 1, 'purpose' => 'Mine', 'starts_at' => '2026-12-06 08:00', 'ends_at' => '2026-12-06 18:00',
        'resource_ids' => [$this->car2->id]])->assertForbidden();
});
