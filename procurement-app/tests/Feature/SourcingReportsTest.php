<?php

use App\Procurement\Models\EvaluationCriterion;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\SupplierDocumentType;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 Phase 2: sourcing and compliance reports. Competition by method,
 * awards made with fewer offers than expected or setting the expected choice
 * aside, late offers, supplier document compliance, and an events CSV with
 * no bid prices.
 */

it('reports competition, deviations, late offers and supplier compliance, and exports events without prices', function () {
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer, 'manager' => $manager, 'evaluator' => $evaluator] = team();
    as_($requester, 'procurement_requester');
    $requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $this->post(p('supplier-documents/standard'))->assertSessionHasNoErrors();
    // A name that starts like a spreadsheet formula.
    $alpha = supplier('=Alpha Traders');
    $beta = supplier('Beta Supplies');
    $event = issuedRfq($requisition, [$alpha, $beta]);
    $offer = quote($event, $alpha, [1 => '950', 2 => '350']); // 4,150

    // Beta is late: kept for the record, not eligible.
    $this->travel(8)->days();
    $items = inTenant(fn () => $event->items()->get());
    $this->post(p("sourcing/{$event->id}/quotations"), [
        'supplier_id' => $beta->id, 'quoted_on' => now()->toDateString(), 'currency' => 'SSP',
        'lines' => $items->map(fn ($item) => ['sourcing_item_id' => $item->id, 'unit_price' => '500', 'compliant' => true])->all(),
    ])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/evaluation"))->assertSessionHasNoErrors();

    as_($evaluator, 'procurement_evaluator');
    $criteria = inTenant(fn () => $event->criteria()->get());
    $this->post(p("sourcing/{$event->id}/quotations/{$offer->id}/evaluate"), ['results' => $criteria->mapWithKeys(fn (EvaluationCriterion $c) => [
        $c->id => $c->kind === 'pass_fail' ? ['passed' => true] : ['score' => 7],
    ])->all()])->assertSessionHasNoErrors();

    as_($officer, 'procurement_officer');
    $this->post(p("sourcing/{$event->id}/award"), [
        'quotation_id' => $offer->id, 'justification' => 'Only eligible offer.', 'deviation_reason' => 'Only one offer arrived in time.',
    ])->assertSessionHasNoErrors();
    as_($manager, 'procurement_manager');
    $award = award($event);
    decide("sourcing/{$event->id}/awards/{$award->id}/decide")->assertSessionHasNoErrors();

    $this->get(p('reports'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('sourcing.events', 1)
        ->where('sourcing.byMethod.0', fn ($rfq) => $rfq['method'] === 'rfq' && $rfq['awarded'] === 1 && $rfq['averageOffers'] == 1
            && $rfq['belowMinimum'] === 1 && $rfq['deviations'] === 1)
        ->where('sourcing.late', ['received' => 1, 'accepted' => 0])
        // Nobody has filed the required documents yet.
        ->where('sourcing.suppliers', ['active' => 2, 'complete' => 0, 'expired' => 0, 'missing' => 2, 'pending' => 0]));

    $csv = $this->get(p('reports/sourcing.csv'))->assertOk()->streamedContent();
    expect($csv)->toContain($event->number)->toContain(',"\'=Alpha Traders",')->toContain(',approved,yes,')
        ->not->toContain('4150')->not->toContain('4,150');
    expect(inTenant(fn () => Quotation::query()->where('supplier_id', $beta->id)->sole()->eligible))->toBeFalse()
        ->and(inTenant(fn () => SupplierDocumentType::query()->where('required', true)->count()))->toBeGreaterThan(0);

    as_($evaluator, 'procurement_evaluator');
    $this->get(p('reports/sourcing.csv'))->assertForbidden();
});
