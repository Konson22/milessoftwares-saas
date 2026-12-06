<?php

use App\Procurement\Models\AuditEvent;
use App\Procurement\Models\Committee;
use App\Procurement\Models\EvaluationCriterion;
use App\Procurement\Models\SourcingEvent;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 D6: evaluation committees and conflict-of-interest declarations.
 * The policy may require a committee for a method; its members are fixed
 * at issue; only scoring members evaluate; with declarations required,
 * nobody scores before declaring, and a declared conflict excludes the
 * person and their scores for good.
 */

beforeEach(function () {
    $this->team = team();
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    $this->second = actingAsRole('procurement_evaluator', name: 'Second evaluator');
    $this->watcher = actingAsRole('procurement_evaluator', name: 'Watcher');
    as_($requester, 'procurement_requester');
    $this->requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $this->alpha = supplier('Alpha Traders');
    $this->beta = supplier('Beta Supplies');
});

/** A committee with these members (user => role), made by the officer. */
function committee(string $name, array $members): Committee
{
    test()->post(p('committees'), ['name' => $name])->assertSessionHasNoErrors();
    $committee = inTenant(fn () => Committee::query()->where('name', $name)->sole());
    foreach ($members as [$user, $role]) {
        test()->post(p("committees/{$committee->id}/members"), ['user_id' => $user->id, 'role' => $role])->assertSessionHasNoErrors();
    }

    return $committee;
}

/** A draft RFQ with both suppliers invited and the standard criteria. */
function committeeDraft(): SourcingEvent
{
    test()->post(p('sourcing'), ['requisition_id' => test()->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->latest()->firstOrFail());
    test()->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => [test()->alpha->id, test()->beta->id]])->assertSessionHasNoErrors();
    test()->put(p("sourcing/{$event->id}/criteria"), ['criteria' => [
        ['name' => 'Meets the specification', 'kind' => 'pass_fail', 'mandatory' => true],
        ['name' => 'After-sales support', 'kind' => 'score', 'max_score' => 10],
    ]])->assertSessionHasNoErrors();

    return $event;
}

/** Posts one person's scores: pass, and this score on the scored criterion. */
function scoreAs($user, SourcingEvent $event, $quotation, int $score)
{
    as_($user, 'procurement_evaluator');
    $criteria = inTenant(fn () => $event->criteria()->get());

    $response = test()->post(p("sourcing/{$event->id}/quotations/{$quotation->id}/evaluate"), ['results' => $criteria->mapWithKeys(fn (EvaluationCriterion $c) => [
        $c->id => $c->kind === 'pass_fail' ? ['passed' => true] : ['score' => $score],
    ])->all()]);
    as_(test()->team['officer'], 'procurement_officer');

    return $response;
}

/** Runs an issued event to evaluation with one offer from each supplier. */
function toEvaluation(SourcingEvent $event): array
{
    $alpha = quote($event, test()->alpha, [1 => '1000', 2 => '400']);
    $beta = quote($event, test()->beta, [1 => '900', 2 => '400']);
    test()->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();
    test()->post(p("sourcing/{$event->id}/evaluation"))->assertSessionHasNoErrors();

    return [$alpha, $beta];
}

it('keeps committee names unique and one chair, takes only members of the organization, and is managed by sourcing managers', function () {
    $evaluator = $this->team['evaluator'];
    $committee = committee('Tender committee', [[$evaluator, 'chair']]);

    $this->post(p('committees'), ['name' => ' tender  COMMITTEE '])->assertSessionHasErrors(['name' => 'A committee already has this name.']);
    $this->post(p("committees/{$committee->id}/members"), ['user_id' => $this->second->id, 'role' => 'chair'])
        ->assertSessionHasErrors(['role' => 'Evaluator already chairs this committee. Change their role first.']);
    $outsider = $this->platformUser(['name' => 'Outsider']);
    $this->post(p("committees/{$committee->id}/members"), ['user_id' => $outsider->id, 'role' => 'member'])->assertSessionHasErrors('user_id');

    as_($evaluator, 'procurement_evaluator');
    $this->get(p('committees'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('committees/index')->where('canManage', false)->has('committees', 1));
    $this->post(p('committees'), ['name' => 'Mine'])->assertForbidden();
});

it('needs the committee the policy asks for, and fixes its members when the event is issued', function () {
    settings(['committee_methods' => ['rfq']]);
    $event = committeeDraft();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasErrors(['committee_id' => 'Your policy needs an evaluation committee for this method. Choose one before issuing.']);

    $empty = committee('Observers only', [[$this->watcher, 'observer']]);
    $this->put(p("sourcing/{$event->id}/committee"), ['committee_id' => $empty->id])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasErrors(['committee_id' => 'Observers only has nobody who scores offers. Add a chair, member or evaluator.']);

    $panel = committee('Evaluation panel', [[$this->team['evaluator'], 'chair'], [$this->watcher, 'observer']]);
    $this->put(p("sourcing/{$event->id}/committee"), ['committee_id' => $panel->id])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();

    // Changing the committee later does not change the running event.
    $this->post(p("committees/{$panel->id}/members"), ['user_id' => $this->second->id, 'role' => 'member'])->assertSessionHasNoErrors();
    $this->put(p("sourcing/{$event->id}/committee"), ['committee_id' => null])->assertSessionHasErrors('committee_id');
    $fresh = inTenant(fn () => $event->fresh());
    expect(collect($fresh->committee_snapshot)->pluck('name')->all())->toBe(['Evaluator', 'Watcher'])
        ->and($fresh->policy_snapshot['committee_required'])->toBeTrue();
});

it('lets only the committee\'s scoring members evaluate', function () {
    $event = committeeDraft();
    $panel = committee('Evaluation panel', [[$this->team['evaluator'], 'chair'], [$this->watcher, 'observer']]);
    $this->put(p("sourcing/{$event->id}/committee"), ['committee_id' => $panel->id])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();
    [$alpha] = toEvaluation($event);

    scoreAs($this->second, $event, $alpha, 7)->assertSessionHasErrors(['results' => 'Only members of the evaluation committee score this event.']);
    scoreAs($this->watcher, $event, $alpha, 7)->assertSessionHasErrors(['results' => 'As observer of the committee you do not score offers.']);
    scoreAs($this->team['evaluator'], $event, $alpha, 7)->assertSessionHasNoErrors();
});

it('asks for a declaration before scoring, and a declared conflict excludes the person and their scores for good', function () {
    settings(['require_conflict_declaration' => true]);
    $event = committeeDraft();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();
    [$alpha, $beta] = toEvaluation($event);
    $evaluator = $this->team['evaluator'];

    scoreAs($evaluator, $event, $alpha, 8)->assertSessionHasErrors(['results' => 'Declare whether you have a conflict of interest before scoring.']);

    // Without a committee the evaluators declare; others do not.
    as_($this->team['requester'], 'procurement_requester', extra: ['procurement.view']);
    $this->post(p("sourcing/{$event->id}/declaration"), ['has_conflict' => false])->assertSessionHasErrors(['has_conflict' => 'Only the evaluators of this event declare conflicts of interest for it.']);

    foreach ([$evaluator, $this->second] as $person) {
        as_($person, 'procurement_evaluator');
        $this->post(p("sourcing/{$event->id}/declaration"), ['has_conflict' => false])->assertSessionHasNoErrors();
    }
    scoreAs($evaluator, $event, $alpha, 2)->assertSessionHasNoErrors();
    scoreAs($this->second, $event, $alpha, 8)->assertSessionHasNoErrors();
    $average = fn () => collect($this->get(p("sourcing/{$event->id}"))->viewData('page')['props']['quotations'])->firstWhere('supplier', 'Alpha Traders')['technical'];
    expect($average())->toEqual(5);

    // The first evaluator turns out to be related to Alpha's owner.
    as_($evaluator, 'procurement_evaluator');
    $this->post(p("sourcing/{$event->id}/declaration"), ['has_conflict' => true])->assertSessionHasErrors(['details' => 'Describe the conflict: which supplier, and how you are connected.']);
    $this->post(p("sourcing/{$event->id}/declaration"), ['has_conflict' => true, 'details' => 'My brother owns Alpha Traders.'])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/declaration"), ['has_conflict' => false])
        ->assertSessionHasErrors(['has_conflict' => 'You declared a conflict for this event. It stays on record and cannot be withdrawn.']);
    scoreAs($evaluator, $event, $beta, 9)->assertSessionHasErrors(['results' => 'You declared a conflict of interest for this event, so you do not evaluate it.']);

    as_($this->team['officer'], 'procurement_officer');
    expect($average())->toEqual(8);
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('committee.declarationRequired', true)
        ->where('committee.declarations', fn ($rows) => collect($rows)->firstWhere('name', 'Evaluator')['details'] === 'My brother owns Alpha Traders.'));
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'sourcing.conflict_declared')->sole()->details))->toBe(['changed_from_no_conflict' => true]);
});

it('keeps committees inside the organization', function () {
    $committee = committee('Acme panel', [[$this->team['evaluator'], 'chair']]);

    $globex = team('globex');
    as_($globex['requester'], 'procurement_requester', 'globex');
    $requisition = requisition(slug: 'globex');
    as_($globex['approver'], 'procurement_department_approver', 'globex');
    decide("requisitions/{$requisition->id}/decide", slug: 'globex');
    as_($globex['officer'], 'procurement_officer', 'globex');
    $this->post(p('sourcing', 'globex'), ['requisition_id' => $requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasNoErrors();
    $theirs = inTenant(fn () => SourcingEvent::query()->sole(), 'globex');

    $this->put(p("sourcing/{$theirs->id}/committee", 'globex'), ['committee_id' => $committee->id])->assertSessionHasErrors(['committee_id' => 'Choose one of your active committees.']);
    $this->put(p("committees/{$committee->id}", 'globex'), ['name' => 'Taken over'])->assertNotFound();
    $this->get(p('committees', 'globex'))->assertInertia(fn (Assert $page) => $page->has('committees', 0));
});
