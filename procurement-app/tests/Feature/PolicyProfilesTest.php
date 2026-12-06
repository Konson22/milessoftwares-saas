<?php

use App\Procurement\Models\PolicyProfile;
use App\Procurement\Models\SourcingEvent;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 D10: policy profiles and sealing mode. A profile matched by the
 * requisition's funding (or chosen on the draft) changes the method limits,
 * quotations expected, sealing and the rest; the rules are fixed at issue;
 * RFP and tender stay sealed whatever is configured; only settings managers
 * change profiles, everyone in Procurement reads the policy.
 */

beforeEach(function () {
    $this->team = team();
    $this->admin = actingAsRole('procurement_administrator', name: 'Administrator');
    ['requester' => $requester, 'approver' => $approver] = $this->team;
    as_($requester, 'procurement_requester');
    $this->requisition = requisition(['funding_reference' => 'Grant USAID-BHA-7781']);
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
});

function profile(array $data): PolicyProfile
{
    as_(test()->admin, 'procurement_administrator');
    test()->post(p('policy/profiles'), $data)->assertSessionHasNoErrors();
    as_(test()->team['officer'], 'procurement_officer');

    return inTenant(fn () => PolicyProfile::query()->where('name', $data['name'])->sole());
}

function draft(string $method, array $extra = [])
{
    return test()->post(p('sourcing'), [
        'requisition_id' => test()->requisition->id, 'method' => $method, 'quotes_due_at' => now()->addWeek()->toDateTimeString(), ...$extra,
    ]);
}

it('follows the profile the funding matches: its limits, quotations expected and sealing', function () {
    $usaid = profile([
        'name' => 'USAID awards', 'funding_match' => 'usaid',
        'min_quotations' => 5, 'method_limits' => ['rfq' => '1000'], 'sealed_methods' => ['single_source'],
    ]);

    draft('rfq')->assertSessionHasErrors(['method' => 'Request for quotation is limited to SSP 1,000.00 here. Use a more competitive method.']);
    draft('single_source', ['method_reason' => 'Only authorized dealer.'])->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->sole());
    expect($event->policy_profile_id)->toBe($usaid->id)->and($event->sealed)->toBeTrue()
        ->and(inTenant(fn () => $event->policy()))->toMatchArray(['min_quotations' => 5, 'profile' => 'USAID awards']);

    // A sealed method stays sealed whatever the form says.
    $this->put(p("sourcing/{$event->id}"), ['title' => $event->title, 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'sealed' => false])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $event->fresh()->sealed))->toBeTrue();
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('event.policyProfile', 'USAID awards')->where('event.sealedRequired', true)->has('policyProfiles', 1));
});

it('fixes the profile\'s rules at issue, and lets a draft change or drop its profile', function () {
    $fund = profile(['name' => 'Pooled fund', 'min_quotations' => 4, 'late_policy' => 'strict', 'require_conflict_declaration' => '1']);
    draft('rfq')->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->sole());
    expect($event->policy_profile_id)->toBeNull();

    $this->put(p("sourcing/{$event->id}"), ['title' => $event->title, 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'policy_profile_id' => $fund->id])->assertSessionHasNoErrors();
    $alpha = supplier('Alpha Traders');
    $this->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => [$alpha->id]])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();
    $issued = inTenant(fn () => $event->fresh());
    expect($issued->late_policy)->toBe('strict')->and($issued->policy_snapshot)->toMatchArray(['min_quotations' => 4, 'conflict_declaration' => true, 'profile' => 'Pooled fund']);

    // Changing the profile later changes nothing in the running event.
    as_($this->admin, 'procurement_administrator');
    $this->put(p("policy/profiles/{$fund->id}"), ['name' => 'Pooled fund', 'min_quotations' => 2])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $issued->fresh()->policy()['min_quotations']))->toBe(4);
    as_($this->team['officer'], 'procurement_officer');
    $this->put(p("sourcing/{$event->id}"), ['title' => 'x', 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'policy_profile_id' => null])->assertSessionHasErrors();
});

it('seals the methods the organization chooses besides RFP and tender', function () {
    as_($this->admin, 'procurement_administrator');
    $settings = $this->get(p('settings'))->viewData('page')['props']['settings'];
    $this->put(p('settings'), [...$settings, 'sealed_methods' => ['rfq']])->assertSessionHasNoErrors();
    $this->put(p('settings'), [...$settings, 'sealed_methods' => ['tender', 'direct']])->assertSessionHasErrors();

    as_($this->team['officer'], 'procurement_officer');
    draft('rfq')->assertSessionHasNoErrors();
    expect(inTenant(fn () => SourcingEvent::query()->sole()->sealed))->toBeTrue();
});

it('lets everyone in Procurement read the policy, and only settings managers change it', function () {
    profile(['name' => 'ECHO', 'funding_match' => 'ECHO', 'min_quotations' => 3]);
    $this->post(p('policy/profiles'), ['name' => 'Mine'])->assertForbidden();
    $this->get(p('policy'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('policy/index')->where('canManage', false)->has('profiles', 1)->where('profiles.0.changes', ['min_quotations']));

    as_($this->admin, 'procurement_administrator');
    $this->post(p('policy/profiles'), ['name' => ' echo '])->assertSessionHasErrors(['name' => 'A profile already has this name.']);
});

it('keeps policy profiles inside the organization', function () {
    $acme = profile(['name' => 'Acme donor', 'min_quotations' => 6]);

    $globex = team('globex');
    as_($globex['requester'], 'procurement_requester', 'globex');
    $requisition = requisition(slug: 'globex');
    as_($globex['approver'], 'procurement_department_approver', 'globex');
    decide("requisitions/{$requisition->id}/decide", slug: 'globex');
    as_($globex['officer'], 'procurement_officer', 'globex');
    $this->post(p('sourcing', 'globex'), ['requisition_id' => $requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'policy_profile_id' => $acme->id])
        ->assertSessionHasErrors(['policy_profile_id' => 'Choose one of your policy profiles in use.']);
    $this->get(p('policy', 'globex'))->assertInertia(fn (Assert $page) => $page->has('profiles', 0));
});
