<?php

use App\Procurement\Models\EvaluationCriterion;
use App\Procurement\Models\SourcingEvent;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 D5: evaluation methods. Weights must add up to 100 before an
 * event goes out; a weighted evaluation ranks by technical plus financial
 * points; a technical threshold excludes weak offers before price decides;
 * a mandatory failure excludes an offer whatever its price or points.
 */

beforeEach(function () {
    $this->team = team();
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    as_($requester, 'procurement_requester');
    $this->requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $this->cheap = supplier('Cheap Pumps Ltd');
    $this->strong = supplier('Strong Solar Co');
    $this->broken = supplier('Broken Promise Ltd');
});

/** A draft RFQ with these suppliers and this evaluation setup. */
function weightedDraft(array $suppliers, array $setup): SourcingEvent
{
    test()->post(p('sourcing'), ['requisition_id' => test()->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->latest()->firstOrFail());
    test()->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => array_map(fn ($s) => $s->id, $suppliers)])->assertSessionHasNoErrors();
    test()->put(p("sourcing/{$event->id}/criteria"), $setup);

    return inTenant(fn () => $event->fresh());
}

/** Scores every criterion of a quotation: pass_fail by $passed, scored by $score (same for all). */
function score(SourcingEvent $event, $quotation, bool $passed, array $scores): void
{
    $criteria = inTenant(fn () => $event->criteria()->get());
    as_(test()->team['evaluator'], 'procurement_evaluator');
    test()->post(p("sourcing/{$event->id}/quotations/{$quotation->id}/evaluate"), ['results' => $criteria->mapWithKeys(fn (EvaluationCriterion $c) => [
        $c->id => $c->kind === 'pass_fail' ? ['passed' => $passed] : ['score' => $scores[$c->name]],
    ])->all()])->assertSessionHasNoErrors();
    as_(test()->team['officer'], 'procurement_officer');
}

$setup = fn (string $method, array $extra = []) => [
    'evaluation_method' => $method,
    'criteria' => [
        ['name' => 'Meets the specification', 'kind' => 'pass_fail', 'mandatory' => true],
        ['name' => 'Pump efficiency', 'kind' => 'score', 'max_score' => 10, 'weight' => $extra['w1'] ?? 40],
        ['name' => 'After-sales support', 'kind' => 'score', 'max_score' => 10, 'weight' => $extra['w2'] ?? 30],
    ],
    ...array_diff_key($extra, ['w1' => 1, 'w2' => 1]),
];

it('refuses weights that do not add up, and needs a threshold for the technical-first method', function () use ($setup) {
    $event = weightedDraft([$this->cheap], $setup('weighted', ['financial_weight' => 20]));
    expect($event->evaluation_method)->toBe('lowest_compliant');
    $this->put(p("sourcing/{$event->id}/criteria"), $setup('weighted', ['financial_weight' => 20]))
        ->assertSessionHasErrors(['financial_weight' => 'The scored criteria and the price must add up to 100 (now 90).']);
    $this->put(p("sourcing/{$event->id}/criteria"), $setup('technical_then_financial', ['w1' => 60, 'w2' => 40]))->assertSessionHasErrors('min_technical_score');
    $this->put(p("sourcing/{$event->id}/criteria"), $setup('weighted', ['financial_weight' => 30]))->assertSessionHasNoErrors();
    expect(inTenant(fn () => $event->fresh()->evaluation_method))->toBe('weighted');
});

it('ranks a weighted evaluation by technical plus financial points, and asks for a reason to choose otherwise', function () use ($setup) {
    $event = weightedDraft([$this->cheap, $this->strong], $setup('weighted', ['financial_weight' => 30]));
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();
    $cheap = quote($event, $this->cheap, [1 => '800', 2 => '300']);    // 3,500
    $strong = quote($event, $this->strong, [1 => '1000', 2 => '400']);  // 4,400
    $this->post(p("sourcing/{$event->id}/close"));
    $this->post(p("sourcing/{$event->id}/evaluation"));
    score($event, $cheap, true, ['Pump efficiency' => 4, 'After-sales support' => 3]);   // 16 + 9 = 25 technical points
    score($event, $strong, true, ['Pump efficiency' => 9, 'After-sales support' => 9]);  // 36 + 27 = 63

    // Financial: cheap 30, strong 30 × 3,500 / 4,400 = 23.86 → totals 55 and 86.86.
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('event.evaluationMethod', 'weighted')
        ->where('quotations', fn ($rows) => collect($rows)->firstWhere('supplier', 'Strong Solar Co')['rank'] === 1
            && collect($rows)->firstWhere('supplier', 'Strong Solar Co')['totalPoints'] == 86.86
            && collect($rows)->firstWhere('supplier', 'Cheap Pumps Ltd')['totalPoints'] == 55));

    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $cheap->id, 'justification' => 'Cheaper.'])
        ->assertSessionHasErrors(['deviation_reason' => 'Explain the choice: it is not the highest-scoring offer, and only 2 of the 3 quotations expected were received.']);
});

it('excludes offers below the technical threshold, then lets price decide', function () use ($setup) {
    $event = weightedDraft([$this->cheap, $this->strong], $setup('technical_then_financial', ['w1' => 60, 'w2' => 40, 'min_technical_score' => 70]));
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();
    $cheap = quote($event, $this->cheap, [1 => '800', 2 => '300']);
    $strong = quote($event, $this->strong, [1 => '1000', 2 => '400']);
    $this->post(p("sourcing/{$event->id}/close"));
    $this->post(p("sourcing/{$event->id}/evaluation"));
    score($event, $cheap, true, ['Pump efficiency' => 6, 'After-sales support' => 5]);   // 36 + 20 = 56% < 70
    score($event, $strong, true, ['Pump efficiency' => 8, 'After-sales support' => 8]);  // 80%

    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $cheap->id, 'justification' => 'x', 'deviation_reason' => 'y'])
        ->assertSessionHasErrors(['quotation_id' => 'This quotation is below the minimum technical score; it cannot be awarded.']);
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('quotations', fn ($rows) => collect($rows)->firstWhere('supplier', 'Strong Solar Co')['rank'] === 1
            && collect($rows)->firstWhere('supplier', 'Cheap Pumps Ltd')['compliance'] === 'below_technical_minimum'
            && collect($rows)->firstWhere('supplier', 'Cheap Pumps Ltd')['technicalPercent'] == 56));
});

it('never lets a mandatory failure win on price or points', function () use ($setup) {
    $event = weightedDraft([$this->broken, $this->strong], $setup('weighted', ['financial_weight' => 30]));
    $this->post(p("sourcing/{$event->id}/issue"));
    $broken = quote($event, $this->broken, [1 => '100', 2 => '50']);
    $strong = quote($event, $this->strong, [1 => '1000', 2 => '400']);
    $this->post(p("sourcing/{$event->id}/close"));
    $this->post(p("sourcing/{$event->id}/evaluation"));
    score($event, $broken, false, ['Pump efficiency' => 10, 'After-sales support' => 10]);
    score($event, $strong, true, ['Pump efficiency' => 5, 'After-sales support' => 5]);

    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('quotations', fn ($rows) => collect($rows)->firstWhere('supplier', 'Broken Promise Ltd')['rank'] === null
            && collect($rows)->firstWhere('supplier', 'Strong Solar Co')['rank'] === 1));
    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $broken->id, 'justification' => 'x', 'deviation_reason' => 'y'])
        ->assertSessionHasErrors(['quotation_id' => 'This quotation does not meet the requirements; it cannot be awarded.']);
});
