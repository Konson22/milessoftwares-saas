<?php

use App\Logbook\Assignments;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Verification;
use App\Logbook\Models\VerificationItem;

/*
 * ADR-0039 C3 (brief §21; acceptance scenario 15): campaigns with a due
 * date, officers and a custodian scope; the expected snapshot; scans with
 * duplicate detection; wrong custodian, condition mismatch and unable to
 * verify; corrections approved by someone other than the verifier.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->office = inTenant(fn () => Location::query()->create(['name' => 'Juba office']));
    foreach (['VC-L1', 'VC-L2', 'VC-L3', 'VC-L4'] as $code) {
        $this->post(p('resources'), ['code' => $code, 'name' => "{$code} laptop", 'type' => 'Laptop', 'location_id' => $this->office->id, 'condition' => 'good'])
            ->assertSessionHasNoErrors();
    }
    $this->assets = inTenant(fn () => LogResource::query()->where('code', 'like', 'VC-L%')->orderBy('code')->get()->keyBy('code'));
    foreach (['VC-L1', 'VC-L2', 'VC-L3'] as $code) {
        $this->post(p("resources/{$this->assets[$code]->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    }
});

it('verifies one custodian against a snapshot, flags duplicates and waits for approval (scenario 15)', function () {
    $officer = test()->platformUser(['name' => 'Verifier']);
    test()->actingAsMember('acme', rolePermissions('logbook_verification_officer'), user: $officer);
    $this->get(p('verifications'))->assertOk();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('verifications'), [
        'title' => "Writer's laptops", 'holder_type' => 'user', 'holder_id' => $this->team['writer']->id,
        'due_on' => now()->addWeek()->toDateString(), 'officer_ids' => [$officer->id],
    ])->assertSessionHasNoErrors();
    $session = inTenant(fn () => Verification::query()->sole());
    expect($session->officer_ids)->toBe([$officer->id])->and($session->due_on->toDateString())->toBe(now()->addWeek()->toDateString());
    $items = inTenant(fn () => $session->items()->with('resource')->get()->keyBy(fn ($i) => $i->resource->code));
    // Only the custodian's assets, with what was expected at the start.
    expect($items->keys()->sort()->values()->all())->toBe(['VC-L1', 'VC-L2', 'VC-L3'])
        ->and($items['VC-L1']->expected_holder)->toBe('Writer')->and($items['VC-L1']->expected_location)->toBe('Juba office')
        ->and($items['VC-L1']->expected_condition)->toBe('good');

    test()->actingAsMember('acme', rolePermissions('logbook_verification_officer'), user: $officer);
    $url = p("verifications/{$session->id}");
    $this->post("{$url}/scan", ['code' => 'vc-l1'])->assertSessionHas('success');
    $this->post("{$url}/scan", ['code' => 'VC-L1'])->assertSessionHas('error');
    expect(inTenant(fn () => $items['VC-L1']->fresh()))->result->toBe('found')->scan_count->toBe(2);
    // An asset of someone else found with them: unexpected.
    $this->post("{$url}/scan", ['code' => 'VC-L4'])->assertSessionHas('success');

    $this->post("{$url}/items/{$items['VC-L2']->id}", ['result' => 'wrong_custodian'])->assertSessionHasErrors('seen_holder');
    $this->post("{$url}/items/{$items['VC-L2']->id}", ['result' => 'wrong_custodian', 'seen_holder' => 'Other (borrowed it)'])->assertSessionHasNoErrors();
    $this->post("{$url}/items/{$items['VC-L3']->id}", ['result' => 'condition_mismatch'])->assertSessionHasErrors('condition');
    $this->post("{$url}/items/{$items['VC-L3']->id}", ['result' => 'condition_mismatch', 'condition' => 'damaged', 'note' => 'Cracked hinge'])->assertSessionHasNoErrors();
    $this->post("{$url}/close")->assertSessionHasNoErrors();

    // Findings do not overwrite records; the verifier does not approve their own findings.
    expect(inTenant(fn () => $this->assets['VC-L3']->fresh()->condition))->toBe('good');
    $this->post("{$url}/items/{$items['VC-L3']->id}/approve", ['reason' => 'x'])->assertForbidden();
    as_($this->team['manager'], 'logbook_manager');
    $this->post("{$url}/items/{$items['VC-L3']->id}/approve", ['reason' => 'Photo confirms the hinge'])->assertSessionHasNoErrors();
    $this->post("{$url}/items/{$items['VC-L2']->id}/approve", ['reason' => 'Custody to be corrected by a return and reissue'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $this->assets['VC-L3']->fresh()->condition))->toBe('damaged')
        // Custody is never changed by a verification: only by custody workflows.
        ->and(inTenant(fn () => Assignments::custodianRow($this->assets['VC-L2']->id)->user_id))->toBe($this->team['writer']->id);

    $this->get($url)->assertInertia(fn ($page) => $page->where('pending', 1)
        ->where('items', fn ($rows) => collect($rows)->contains(fn ($r) => str_contains($r['label'], 'VC-L4') && $r['expected'] === false && $r['resolution'] === 'pending')));
    expect(inTenant(fn () => VerificationItem::query()->where('resolution', 'approved')->count()))->toBe(2);
});
