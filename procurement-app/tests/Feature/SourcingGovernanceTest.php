<?php

use App\Procurement\Models\AuditEvent;
use App\Procurement\Models\Quotation;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 Phase 1: the deadline policy (strict, record_late, exception)
 * judged on server time; offers received in time are not changed after the
 * deadline; the policy is fixed when the event is issued; sealed bids are
 * opened only by an authorized person who did not prepare the event, and
 * the opening is recorded without amounts.
 */

beforeEach(function () {
    $this->team = team();
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    as_($requester, 'procurement_requester');
    $this->requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $this->alpha = supplier('Alpha Traders');
    $this->beta = supplier('Beta Supplies');
    $this->gamma = supplier('Gamma Imports');
});

function lateQuote($event, $supplier, array $extra = [])
{
    $items = inTenant(fn () => $event->items()->get());

    return test()->post(p("sourcing/{$event->id}/quotations"), [
        'supplier_id' => $supplier->id, 'quoted_on' => now()->toDateString(), 'currency' => 'SSP',
        'lines' => $items->map(fn ($item) => ['sourcing_item_id' => $item->id, 'unit_price' => '500', 'compliant' => true])->all(),
        ...$extra,
    ]);
}

it('refuses late quotations under a strict policy, and keeps in-time offers unchanged after the deadline', function () {
    settings(['late_policy' => 'strict']);
    $event = issuedRfq($this->requisition, [$this->alpha, $this->beta]);
    quote($event, $this->alpha, [1 => '1000', 2 => '400']);

    $this->travel(8)->days();
    lateQuote($event, $this->beta)->assertSessionHasErrors(['quoted_on' => 'The deadline has passed: this event accepts no late quotations.']);
    lateQuote($event, $this->alpha)->assertSessionHasErrors('supplier_id');
    expect(inTenant(fn () => Quotation::query()->where('supplier_id', $this->alpha->id)->sole()->total_minor))->toBe(440000);
});

it('records late quotations outside the competition under record_late, and keeps the policy fixed at issue', function () {
    $event = issuedRfq($this->requisition, [$this->alpha, $this->beta, $this->gamma]);
    quote($event, $this->alpha, [1 => '1000', 2 => '400']);
    $this->travel(8)->days();

    // record_late (the default): kept, flagged, not eligible.
    lateQuote($event, $this->beta)->assertSessionHasNoErrors();
    $late = inTenant(fn () => Quotation::query()->where('supplier_id', $this->beta->id)->sole());
    expect($late->late)->toBeTrue()->and($late->eligible)->toBeFalse();

    // The event keeps the policy it was issued with, whatever the settings say now.
    settings(['late_policy' => 'exception']);
    lateQuote($event, $this->gamma)->assertSessionHasNoErrors();
    expect(inTenant(fn () => Quotation::query()->where('supplier_id', $this->gamma->id)->sole()->eligible))->toBeFalse();

    // On the first event, the late record_late offer cannot be awarded.
    $this->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/evaluation"))->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $late->id, 'justification' => 'Cheapest.'])
        ->assertSessionHasErrors(['quotation_id' => 'This quotation came after the deadline; it is kept for the record and cannot be awarded.']);
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page->where('event.latePolicy', 'record_late'));
});

it('accepts a late quotation under the exception policy only with a reason, and counts it', function () {
    settings(['late_policy' => 'exception']);
    $other = issuedRfq($this->requisition, [$this->alpha]);
    $this->travel(8)->days();
    lateQuote($other, $this->alpha)->assertSessionHasErrors('late_reason');
    lateQuote($other, $this->alpha, ['late_reason' => 'Courier delayed by flooding on the Juba–Bor road; offer sealed on time.'])->assertSessionHasNoErrors();
    $accepted = inTenant(fn () => Quotation::query()->where('sourcing_event_id', $other->id)->sole());
    expect($accepted->eligible)->toBeTrue()->and($accepted->late)->toBeTrue()->and($accepted->late_accepted_by)->toBe($this->team['officer']->id);
});

it('fixes the minimum number of quotations when the event is issued', function () {
    settings(['min_quotations' => 1]);
    $event = issuedRfq($this->requisition, [$this->alpha]);
    settings(['min_quotations' => 5]);
    $q = quote($event, $this->alpha, [1 => '1000', 2 => '400']);
    $this->post(p("sourcing/{$event->id}/close"));
    $this->post(p("sourcing/{$event->id}/evaluation"));
    as_($this->team['evaluator'], 'procurement_evaluator');
    $criteria = inTenant(fn () => $event->criteria()->get());
    $this->post(p("sourcing/{$event->id}/quotations/{$q->id}/evaluate"), ['results' => $criteria->mapWithKeys(fn ($c) => [$c->id => $c->kind === 'pass_fail' ? ['passed' => true] : ['score' => 8]])->all()])
        ->assertSessionHasNoErrors();
    as_($this->team['officer'], 'procurement_officer');
    // One offer met the minimum of 1 in force at issue: no deviation reason is asked for.
    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $q->id, 'justification' => 'Only and compliant.'])->assertSessionHasNoErrors();
});

it('opens sealed bids once, by an authorized person other than the event creator, recorded without amounts', function () {
    $event = issuedRfq($this->requisition, [$this->alpha], 'tender');
    quote($event, $this->alpha, [1 => '1000', 2 => '400']);

    // Not before closing, and never by whoever prepared it.
    as_($this->team['officer'], 'procurement_officer', extra: ['procurement.bids.open']);
    $this->post(p("sourcing/{$event->id}/open-bids"))->assertSessionHasErrors('event');
    $this->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/open-bids"))->assertSessionHasErrors(['event' => 'Whoever prepared the event does not open its sealed bids: another authorized person does.']);

    // Award needs the opening.
    $this->post(p("sourcing/{$event->id}/evaluation"))->assertSessionHasNoErrors();
    $q = inTenant(fn () => Quotation::query()->where('sourcing_event_id', $event->id)->sole());
    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $q->id, 'justification' => 'x'])->assertSessionHasErrors(['quotation_id' => 'Open the sealed bids first.']);

    as_($this->team['manager'], 'procurement_manager');
    $this->post(p("sourcing/{$event->id}/open-bids"))->assertSessionHasNoErrors();
    $opened = inTenant(fn () => AuditEvent::query()->where('action', 'sourcing.bids_opened')->sole());
    expect($opened->details)->toMatchArray(['quotations' => 1])
        ->and(json_encode($opened->details))->not->toContain('4400')
        ->and(json_encode(inTenant(fn () => AuditEvent::query()->where('action', 'quotation.recorded')->sole()->details)))->toContain('sealed');
});
