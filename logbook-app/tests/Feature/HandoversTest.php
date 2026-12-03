<?php

use App\Logbook\Models\AllocationRule;
use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetReplacement;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Notification;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\ResourceCategories;
use Illuminate\Support\Facades\Artisan;

/*
 * ADR-0039 phase A2 (brief §15, §16; acceptance scenarios 7 and 9): issue
 * and return handovers with accessories, conditions and acknowledgements,
 * custody ending only on confirmed receipt, outstanding returns, and
 * temporary replacements linked to the original under allocation rules.
 */

beforeEach(function () {
    $this->team = team();
    $this->officer2 = test()->platformUser(['name' => 'Store Officer']);
    test()->actingAsMember('acme', rolePermissions('logbook_manager'), user: $this->officer2);
    as_($this->team['manager'], 'logbook_manager');
    $this->it = inTenant(function () {
        ResourceCategories::ensure();

        return ResourceCategory::query()->where('key', 'it')->sole();
    });
    $this->store = inTenant(fn () => Location::query()->create(['name' => 'Main ICT store']));
});

function ictAsset(string $code): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} laptop", 'type' => 'Laptop', 'category_id' => test()->it->id])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function custodyOf(LogResource $asset): ResourceAssignment
{
    return inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $asset->id)->where('role', 'custodian')->latest('created_at')->firstOrFail());
}

it('records issue and return handovers, ending custody only on confirmed receipt (scenario 9)', function () {
    $laptop = ictAsset('LT-101');
    $writer = $this->team['writer'];
    $this->post(p("resources/{$laptop->id}/custodian"), [
        'target_type' => 'user', 'target_id' => $writer->id, 'condition' => 'good', 'accessories' => 'Charger, Bag',
        'allocation_type' => 'temporary', 'expected_return_on' => now()->addDays(3)->toDateString(),
    ])->assertSessionHasNoErrors();
    $issue = inTenant(fn () => AssetHandover::query()->sole());
    expect($issue->kind)->toBe('issue')->and($issue->accessories)->toBe(['Charger', 'Bag'])
        ->and($issue->condition)->toBe('good')->and($issue->officer_id)->toBe($this->team['manager']->id)
        ->and($issue->awaitsHolder())->toBeTrue()->and($issue->reference)->toStartWith('HO-');

    // Temporary custody must say when it is due back.
    $other = ictAsset('LT-102');
    $this->post(p("resources/{$other->id}/custodian"), ['target_type' => 'user', 'target_id' => $writer->id, 'allocation_type' => 'temporary'])
        ->assertSessionHasErrors('expected_return_on');

    // Custody of a person is not simply ended: it is returned.
    $custody = custodyOf($laptop);
    $this->post(p("resources/{$laptop->id}/assignments/{$custody->id}/end"))->assertSessionHasErrors('assignment');

    // The holder acknowledges and starts the return; nobody else's handover is theirs to acknowledge.
    as_($writer, 'logbook_contributor');
    $this->get(p('handovers'))->assertInertia(fn ($page) => $page->has('toAcknowledge', 1)->has('myAssets', 1));
    $this->post(p("handovers/{$issue->id}/acknowledge"))->assertSessionHasNoErrors();
    $this->post(p("custody/{$custody->id}/return"), [
        'accessories' => 'Charger', 'missing_accessories' => 'Bag', 'condition' => 'fair', 'faults' => 'Sticky keyboard',
        'damaged' => '1', 'return_location_id' => $this->store->id,
    ])->assertSessionHasNoErrors();
    $return = inTenant(fn () => AssetHandover::query()->where('kind', 'return')->sole());
    expect($return->status)->toBe('awaiting_receipt')->and($return->holder_ack_method)->toBe('in_app')
        ->and($return->missing_accessories)->toBe(['Bag']);
    // Not returned yet: custody still open, and the holder cannot confirm their own receipt.
    expect(custodyOf($laptop)->ended_at)->toBeNull();
    $this->post(p("handovers/{$return->id}/receive"))->assertForbidden();
    $this->post(p("custody/{$custody->id}/return"), ['return_location_id' => $this->store->id])->assertSessionHasErrors('return');

    // Outstanding returns stay visible to officers until received.
    as_($this->team['manager'], 'logbook_manager');
    $this->get(p('handovers'))->assertInertia(fn ($page) => $page->has('toReceive', 1)->where('outstanding.0.returning', true));
    $this->post(p("handovers/{$return->id}/receive"), ['reason' => 'Checked at the store'])->assertSessionHasNoErrors();

    expect(custodyOf($laptop)->ended_at)->not->toBeNull();
    $fresh = inTenant(fn () => $laptop->fresh());
    expect($fresh->location_id)->toBe($this->store->id)->and($fresh->condition)->toBe('fair');
    $this->get(p("handovers/{$return->id}/pdf"))->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('records signed paper forms for people without a login, and reminds about overdue returns', function () {
    $laptop = ictAsset('LT-111');
    $guard = inTenant(fn () => Person::query()->create(['name' => 'Night Guard', 'employment_status' => 'active']));
    $this->post(p("resources/{$laptop->id}/custodian"), [
        'target_type' => 'person', 'target_id' => $guard->id, 'allocation_type' => 'temporary', 'expected_return_on' => now()->addDay()->toDateString(),
    ])->assertSessionHasNoErrors();
    $issue = inTenant(fn () => AssetHandover::query()->sole());
    $this->post(p("handovers/{$issue->id}/paper"))->assertSessionHasErrors('note');
    $this->post(p("handovers/{$issue->id}/paper"), ['note' => 'HR file 7'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $issue->fresh()->holder_ack_method))->toBe('paper');

    $this->travel(3)->days();
    Artisan::call('logbook:operations');
    Artisan::call('logbook:operations');
    $notices = inTenant(fn () => Notification::query()->where('event', 'return.overdue')->get());
    expect($notices->pluck('user_id')->unique()->all())->toContain($this->team['manager']->id)
        ->and($notices->where('user_id', $this->team['manager']->id))->toHaveCount(1);
    $this->get(p('handovers'))->assertInertia(fn ($page) => $page->where('outstanding.0.overdue', true));
});

it('issues a temporary replacement under an approved exception, linked to the original and its repair (scenario 7)', function () {
    $this->post(p('allocation-rules'), ['category_id' => $this->it->id, 'name' => 'One laptop', 'max_active' => 1])->assertSessionHasNoErrors();
    [$original, $spare] = [ictAsset('LT-121'), ictAsset('LT-122')];
    $writer = $this->team['writer']->id;
    $this->post(p("resources/{$original->id}/custodian"), ['target_type' => 'user', 'target_id' => $writer])->assertSessionHasNoErrors();
    $until = now()->addDays(10)->toDateString();
    $request = ['original_resource_id' => $original->id, 'replacement_resource_id' => $spare->id, 'reason' => 'Screen broken, under repair', 'expected_return_on' => $until, 'accessories' => 'Charger'];

    // At the limit: no silent bypass.
    $this->post(p('replacements'), $request)->assertSessionHasErrors('target_id');

    $exception = inTenant(fn () => PolicyException::query()->create([
        'reference' => 'PEX-T-9', 'rule_id' => AllocationRule::query()->sole()->id, 'category_id' => $this->it->id, 'holder_type' => 'user',
        'holder_id' => $writer, 'justification' => 'Temporary replacement during repair.', 'status' => 'approved',
        'effective_from' => now()->toDateString(), 'expires_on' => $until, 'requested_by' => $this->team['manager']->id, 'decided_by' => $this->officer2->id, 'decided_at' => now(),
    ]));
    $this->post(p('replacements'), $request)->assertSessionHasNoErrors();
    $replacement = inTenant(fn () => AssetReplacement::query()->sole());
    $custody = custodyOf($spare);
    expect($replacement->original_resource_id)->toBe($original->id)->and($custody->allocation_type)->toBe('replacement')
        ->and($custody->policy_exception_id)->toBe($exception->id)->and($custody->expected_return_on->toDateString())->toBe($until);
    expect(inTenant(fn () => AssetHandover::query()->where('log_resource_id', $spare->id)->sole()->source_reference))->toBe($replacement->reference);

    // Permanent only if the rule then allows it: not while the original is still held.
    $this->post(p("replacements/{$replacement->id}/permanent"))->assertSessionHasErrors('replacement');

    // Returning the replacement resolves it.
    $this->post(p("custody/{$custody->id}/return"), ['return_location_id' => $this->store->id])->assertSessionHasNoErrors();
    $return = inTenant(fn () => AssetHandover::query()->where('kind', 'return')->sole());
    as_($this->officer2, 'logbook_manager');
    $this->post(p("handovers/{$return->id}/receive"))->assertSessionHasNoErrors();
    $resolved = inTenant(fn () => $replacement->fresh());
    expect($resolved->status)->toBe('resolved')->and($resolved->resolution)->toBe('replacement_returned');
});

it('keeps the warranty claim reference on a work order', function () {
    $laptop = ictAsset('LT-131');
    $this->post(p('maintenance'), ['resource_id' => $laptop->id, 'title' => 'Battery swells'])->assertSessionHasNoErrors();
    $record = inTenant(fn () => Maintenance::query()->sole());
    as_($this->officer2, 'logbook_manager');
    $this->post(p("maintenance/{$record->id}/approve"))->assertSessionHasNoErrors();
    $this->post(p("maintenance/{$record->id}/assign"), ['provider' => 'Dealer workshop', 'warranty_claim_reference' => 'WC-2026-44'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $record->fresh()->warranty_claim_reference))->toBe('WC-2026-44');
});
