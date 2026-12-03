<?php

use App\Logbook\Models\ApprovalDecision;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Notification;
use Illuminate\Support\Facades\Artisan;

/*
 * ADR-0039 D1/D2 (brief §11, §23; acceptance scenarios 8 and 16):
 * configured approval steps by named or any approvers, never the
 * requester, never one person twice; the approvals inbox; escalation of
 * overdue requests to the configured recipient, once.
 */

beforeEach(function () {
    $this->team = team();
    $this->first = test()->platformUser(['name' => 'First Approver']);
    $this->second = test()->platformUser(['name' => 'Second Approver']);
    $this->boss = test()->platformUser(['name' => 'Escalation Lead']);
    foreach ([$this->first, $this->second, $this->boss] as $u) {
        test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: $u);
        $this->get(p('approvals'))->assertOk();
    }
    as_($this->team['manager'], 'logbook_manager');
    $this->store = inTenant(fn () => Location::query()->create(['name' => 'Store']));
    $this->post(p('resources'), ['code' => 'APR-1', 'name' => 'Projector', 'type' => 'Printer'])->assertSessionHasNoErrors();
    $this->asset = inTenant(fn () => LogResource::query()->where('code', 'APR-1')->sole());
});

function asApprover($user): void
{
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: $user);
}

it('runs a two-step approval by named, distinct approvers (scenario 8)', function () {
    $this->post(p('approval-rules'), [
        'request_type' => 'transfer', 'step1_approver_id' => $this->first->id, 'two_steps' => true, 'due_days' => 2, 'escalate_to' => $this->boss->id,
    ])->assertSessionHasNoErrors();
    $this->post(p('approval-rules'), ['request_type' => 'transfer', 'two_steps' => true, 'step1_approver_id' => $this->first->id, 'step2_approver_id' => $this->first->id])
        ->assertSessionHasErrors('step2_approver_id');

    $this->post(p("resources/{$this->asset->id}/transfers"), ['to_location_id' => $this->store->id, 'reason' => 'Store it'])->assertSessionHasNoErrors();
    $t = inTenant(fn () => AssetTransfer::query()->sole());
    // The requester never approves.
    $this->post(p("transfers/{$t->id}/approve"))->assertSessionHasErrors('decision_note');

    // Step 1 is the named approver's.
    asApprover($this->second);
    $this->post(p("transfers/{$t->id}/approve"))->assertForbidden();
    asApprover($this->first);
    $this->get(p('approvals'))->assertInertia(fn ($page) => $page->where('counts.mine', 1)->where('rows.0.step', 'Step 1 of 2'));
    $this->post(p("transfers/{$t->id}/approve"), ['reason' => 'Fine by me'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $t->fresh()->status))->toBe('requested');
    // Not twice by the same person.
    $this->post(p("transfers/{$t->id}/approve"))->assertSessionHasErrors('decision_note');

    asApprover($this->second);
    $this->get(p('approvals'))->assertInertia(fn ($page) => $page->where('rows.0.step', 'Step 2 of 2')->where('rows.0.approvedBy', ['First Approver'])->where('rows.0.mine', true));
    $this->post(p("transfers/{$t->id}/approve"))->assertSessionHasNoErrors();
    expect(inTenant(fn () => $t->fresh()->status))->toBe('approved')
        ->and(inTenant(fn () => ApprovalDecision::query()->where('subject_id', $t->id)->orderBy('step')->pluck('decided_by')->all()))->toBe([$this->first->id, $this->second->id]);
});

it('rejects at any step, and escalates overdue requests once to the named lead (scenario 16)', function () {
    $this->post(p('approval-rules'), ['request_type' => 'transfer', 'two_steps' => true, 'due_days' => 1, 'escalate_to' => $this->boss->id])->assertSessionHasNoErrors();
    $this->post(p("resources/{$this->asset->id}/transfers"), ['to_location_id' => $this->store->id, 'reason' => 'Store it'])->assertSessionHasNoErrors();
    $t = inTenant(fn () => AssetTransfer::query()->sole());

    $this->travel(2)->days();
    Artisan::call('logbook:operations');
    Artisan::call('logbook:operations');
    $notices = inTenant(fn () => Notification::query()->where('event', 'approval.overdue')->get());
    expect($notices)->toHaveCount(1)->and($notices[0]->user_id)->toBe($this->boss->id);
    asApprover($this->first);
    $this->get(p('approvals'))->assertInertia(fn ($page) => $page->where('counts.overdue', 1));

    $this->post(p("transfers/{$t->id}/approve"))->assertSessionHasNoErrors();
    asApprover($this->second);
    $this->post(p("transfers/{$t->id}/reject"), ['reason' => 'Store is full'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $t->fresh()->status))->toBe('rejected');

    // Only Logbook managers configure rules.
    $this->post(p('approval-rules'), ['request_type' => 'disposal'])->assertForbidden();
});
