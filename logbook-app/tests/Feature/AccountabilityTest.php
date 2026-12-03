<?php

use App\Logbook\Assignments;
use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Reminder;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\Verification;
use App\Logbook\Models\WorkFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * ADR-0034 phase 3: transfers move custody and location only when the
 * receiver confirms; disposal is approved by someone else and keeps every
 * record; verification counts reconcile into issues and moves; QR labels
 * carry an opaque token behind sign-in; documents remind before they
 * expire; costs stay per currency.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

function accountAsset(string $code = 'LAP-01', array $extra = []): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Laptop', ...$extra])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function place(string $name, ?string $parent = null): Location
{
    test()->post(p('locations'), ['name' => $name, 'parent_id' => $parent, 'active' => true])->assertSessionHasNoErrors();

    return inTenant(fn () => Location::query()->where('name', $name)->sole());
}

it('moves custody and location only when the receiver confirms an approved transfer', function () {
    $store = place('Store');
    $asset = accountAsset();
    $writer = $this->team['writer'];

    $this->post(p("resources/{$asset->id}/transfers"), ['to_type' => 'user', 'to_id' => $writer->id, 'to_location_id' => $store->id, 'reason' => 'New field officer'])
        ->assertSessionHasNoErrors();
    $transfer = inTenant(fn () => AssetTransfer::query()->sole());
    expect($transfer->reference)->toStartWith('TR-')->and($transfer->status)->toBe('requested');
    // One at a time per asset.
    $this->post(p("resources/{$asset->id}/transfers"), ['to_location_id' => $store->id, 'reason' => 'Again'])->assertSessionHasErrors('resource');
    // Whoever asked does not approve; nobody receives before approval.
    $this->post(p("transfers/{$transfer->id}/approve"))->assertSessionHasErrors('decision_note');
    as_($writer, 'logbook_contributor');
    $this->post(p("transfers/{$transfer->id}/receive"))->assertSessionHasErrors('transfer');

    $supervisor = actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post(p("transfers/{$transfer->id}/approve"))->assertSessionHasNoErrors();
    expect($transfer->fresh()->status)->toBe('approved')->and($asset->fresh()->location_id)->toBeNull();
    // Only the receiving member confirms a transfer to them.
    $this->post(p("transfers/{$transfer->id}/receive"))->assertForbidden();

    // ADR-0039 B2: it changes place, so it is dispatched before anyone receives it.
    as_($writer, 'logbook_contributor');
    $this->post(p("transfers/{$transfer->id}/receive"), ['received_condition' => 'good'])->assertSessionHasErrors('transfer');
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('transfers/dispatch'), ['transfer_ids' => [$transfer->id], 'carrier' => 'Driver Deng'])->assertSessionHasNoErrors();
    expect($transfer->fresh()->status)->toBe('in_transit');

    as_($writer, 'logbook_contributor');
    $this->get(p('transfers'))->assertOk()->assertInertia(fn ($page) => $page->where('transfers.data.0.can.receive', true));
    $this->post(p("transfers/{$transfer->id}/receive"), ['received_condition' => 'good'])->assertSessionHasNoErrors();

    $asset = $asset->fresh();
    expect($transfer->fresh()->status)->toBe('completed')->and($transfer->fresh()->received_by)->toBe($writer->id)
        ->and($asset->location_id)->toBe($store->id)->and($asset->condition)->toBe('good')
        ->and(inTenant(fn () => Assignments::custodianRow($asset->id)?->user_id))->toBe($writer->id);
    $actions = inTenant(fn () => AuditEvent::query()->where('subject_id', $asset->id)->pluck('action')->all());
    expect($actions)->toContain('resource.transfer_requested', 'resource.transfer_approved', 'resource.transfer_completed', 'resource.location_changed');
    expect($supervisor->id)->not->toBe($writer->id);
});

it('lets a requester cancel, and an approver reject with a reason', function () {
    $store = place('Store');
    $asset = accountAsset();
    $this->post(p("resources/{$asset->id}/transfers"), ['to_location_id' => $store->id, 'reason' => 'Tidy up'])->assertSessionHasNoErrors();
    $first = inTenant(fn () => AssetTransfer::query()->sole());
    $this->post(p("transfers/{$first->id}/cancel"), ['reason' => 'Not needed'])->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe('cancelled');

    $this->post(p("resources/{$asset->id}/transfers"), ['to_location_id' => $store->id, 'reason' => 'Tidy up'])->assertSessionHasNoErrors();
    $second = inTenant(fn () => AssetTransfer::query()->where('status', 'requested')->sole());
    actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post(p("transfers/{$second->id}/reject"))->assertSessionHasErrors('decision_note');
    $this->post(p("transfers/{$second->id}/reject"), ['reason' => 'Store is full'])->assertSessionHasNoErrors();
    expect($second->fresh()->status)->toBe('rejected')->and($asset->fresh()->location_id)->toBeNull();

    // People without transfer permissions do not ask for transfers.
    as_($this->team['viewer'], 'logbook_viewer');
    $this->post(p("resources/{$asset->id}/transfers"), ['to_location_id' => $store->id, 'reason' => 'x'])->assertForbidden();
});

it('disposes of an asset only after someone else approves, keeping every record', function () {
    $asset = accountAsset();
    // ADR-0039 C4: a person's custody ends by a return; a store's custody ends with the disposal.
    $this->post(p("resources/{$asset->id}/custodian"), ['target_type' => 'location', 'target_id' => place('Store')->id])->assertSessionHasNoErrors();

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("resources/{$asset->id}/disposals"), ['method' => 'scrapped', 'reason' => 'Broken screen'])->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("resources/{$asset->id}/disposals"), ['method' => 'sold', 'reason' => 'Beyond economic repair'])->assertSessionHasNoErrors();
    $disposal = inTenant(fn () => AssetDisposal::query()->sole());
    expect($disposal->reference)->toStartWith('DSP-');
    $this->post(p("disposals/{$disposal->id}/approve"))->assertSessionHasErrors('decision_note');
    // A supervisor requests disposals but does not approve them.
    actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post(p("disposals/{$disposal->id}/approve"))->assertForbidden();

    actingAsRole('logbook_administrator', name: 'Admin');
    $this->post(p("disposals/{$disposal->id}/approve"), ['reason' => 'Agreed'])->assertSessionHasNoErrors();
    expect($asset->fresh()->lifecycle_stage)->not->toBe('disposed');
    // Recorded once it has happened, with what came back in its own currency.
    $this->post(p("disposals/{$disposal->id}/complete"), ['disposed_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('disposed_on');
    $this->post(p("disposals/{$disposal->id}/complete"), ['value' => '150'])->assertSessionHasErrors('value_currency');
    // A laptop stores data: the wipe is evidenced first (ADR-0039 C4).
    $wiped = ['sanitization_method' => 'wiped', 'sanitization_reference' => 'WIPE-12', 'sanitized_by' => 'ICT unit', 'sanitized_on' => now()->toDateString()];
    $this->post(p("disposals/{$disposal->id}/complete"), ['recipient' => 'Local buyer', 'value' => '150', 'value_currency' => 'usd'])->assertSessionHasErrors('sanitization_method');
    $this->post(p("disposals/{$disposal->id}/complete"), ['recipient' => 'Local buyer', 'value' => '150', 'value_currency' => 'usd', ...$wiped])->assertSessionHasNoErrors();

    $asset = $asset->fresh();
    expect($asset->lifecycle_stage)->toBe('disposed')->and($asset->operational_status)->toBe('inactive')
        ->and($disposal->fresh()->value_currency)->toBe('USD')
        ->and(inTenant(fn () => Assignments::custodianRow($asset->id, now()->addDay()->toDateString())))->toBeNull()
        ->and(inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $asset->id)->count()))->toBe(1);
    // A disposed asset is not moved, nor disposed of again, nor set back by hand.
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("resources/{$asset->id}/transfers"), ['to_type' => 'user', 'to_id' => $this->team['other']->id, 'reason' => 'x'])->assertSessionHasErrors('resource');
    $this->post(p("resources/{$asset->id}/disposals"), ['method' => 'scrapped', 'reason' => 'x'])->assertSessionHasErrors('method');
    $this->put(p("resources/{$asset->id}/lifecycle"), ['lifecycle_stage' => 'active'])->assertSessionHasErrors();
});

it('refuses to complete a disposal while maintenance is open', function () {
    $asset = accountAsset();
    $this->post(p('maintenance'), ['resource_id' => $asset->id, 'title' => 'Fix hinge', 'priority' => 'normal'])->assertSessionHasNoErrors();
    $this->post(p("resources/{$asset->id}/disposals"), ['method' => 'scrapped', 'reason' => 'Old'])->assertSessionHasNoErrors();
    $disposal = inTenant(fn () => AssetDisposal::query()->sole());
    actingAsRole('logbook_administrator', name: 'Admin');
    $this->post(p("disposals/{$disposal->id}/approve"))->assertSessionHasNoErrors();
    $this->post(p("disposals/{$disposal->id}/complete"))->assertSessionHasErrors('disposal');
    $record = inTenant(fn () => Maintenance::query()->sole());
    $this->post(p("maintenance/{$record->id}/cancel"), ['reason' => 'Being scrapped'])->assertSessionHasNoErrors();
    $this->post(p("disposals/{$disposal->id}/complete"), [
        'sanitization_method' => 'destroyed', 'sanitization_reference' => 'SHRED-3', 'sanitized_by' => 'Recycler', 'sanitized_on' => now()->toDateString(),
    ])->assertSessionHasNoErrors();
    expect($asset->fresh()->lifecycle_stage)->toBe('disposed');
});

it('counts the assets of a place and reconciles into issues and moves', function () {
    $site = place('Juba office');
    $room = place('Room 2', $site->id);
    $yard = place('Yard');
    $a = accountAsset('LAP-01', ['location_id' => $site->id]);
    $b = accountAsset('LAP-02', ['location_id' => $room->id]);
    $c = accountAsset('LAP-03', ['location_id' => $room->id]);
    $outside = accountAsset('LAP-04', ['location_id' => $yard->id]);

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('verifications'), ['title' => 'June count', 'location_id' => $site->id])->assertForbidden();

    actingAsRole('logbook_inspector', name: 'Inspector');
    $this->post(p('verifications'), ['title' => 'June count'])->assertSessionHasErrors('location_id');
    $this->post(p('verifications'), ['title' => 'June count', 'location_id' => $site->id])->assertSessionHasNoErrors();
    $session = inTenant(fn () => Verification::query()->sole());
    $items = inTenant(fn () => $session->items()->get()->keyBy('resource_id'));
    // The place and the places in it, nothing else.
    expect($items->keys()->sort()->values()->all())->toBe(collect([$a->id, $b->id, $c->id])->sort()->values()->all());

    $url = p("verifications/{$session->id}");
    $this->post("{$url}/items/{$items[$a->id]->id}", ['result' => 'found', 'condition' => 'fair'])->assertSessionHasNoErrors();
    $this->post("{$url}/items/{$items[$b->id]->id}", ['result' => 'missing'])->assertSessionHasErrors('note');
    $this->post("{$url}/items/{$items[$b->id]->id}", ['result' => 'missing', 'note' => 'Searched rooms 1-3'])->assertSessionHasNoErrors();
    $this->post("{$url}/close")->assertSessionHasErrors('verification');
    $this->post("{$url}/items/{$items[$c->id]->id}", ['result' => 'elsewhere'])->assertSessionHasErrors('seen_location_id');
    $this->post("{$url}/items/{$items[$c->id]->id}", ['result' => 'elsewhere', 'seen_location_id' => $site->id])->assertSessionHasNoErrors();
    // Found there but not expected.
    $this->post("{$url}/found", ['code' => 'NOPE'])->assertSessionHasErrors('code');
    $this->post("{$url}/found", ['code' => 'LAP-04'])->assertSessionHasNoErrors();

    $this->post("{$url}/close")->assertSessionHasNoErrors();
    $session = $session->fresh();
    expect($session->status)->toBe('closed')
        ->and($session->summary)->toMatchArray(['expected' => 3, 'unexpected' => 1, 'found' => 2, 'missing' => 1, 'elsewhere' => 1, 'damaged' => 0]);
    $issue = inTenant(fn () => LogException::query()->where('resource_id', $b->id)->sole());
    expect($issue->category)->toBe('missing')->and($issue->severity)->toBe('high')
        // ADR-0039 C3: closing changes no official record; discrepancies wait for approval.
        ->and($c->fresh()->location_id)->toBe($room->id)->and($outside->fresh()->location_id)->toBe($yard->id)
        ->and($a->fresh()->last_verified_at)->not->toBeNull();
    $pending = inTenant(fn () => $session->items()->where('resolution', 'pending')->pluck('resource_id')->sort()->values()->all());
    expect($pending)->toBe(collect([$b->id, $c->id, $outside->id])->sort()->values()->all());
    // Closed is closed.
    $this->post("{$url}/items/{$items[$a->id]->id}", ['result' => 'found'])->assertSessionHasErrors('verification');

    // Someone else approves or rejects each correction.
    actingAsRole('logbook_approver', name: 'Approver');
    $this->post("{$url}/items/{$items[$c->id]->id}/approve")->assertSessionHasErrors('resolution_note');
    $this->post("{$url}/items/{$items[$c->id]->id}/approve", ['reason' => 'Seen in the main office'])->assertSessionHasNoErrors();
    $this->post("{$url}/items/{$items[$b->id]->id}/approve", ['reason' => 'Not found after a second search'])->assertSessionHasNoErrors();
    $unexpected = inTenant(fn () => $session->items()->where('resource_id', $outside->id)->sole());
    $this->post("{$url}/items/{$unexpected->id}/reject", ['reason' => 'Only passing through for a meeting'])->assertSessionHasNoErrors();
    expect($c->fresh()->location_id)->toBe($site->id)->and($b->fresh()->lost_at)->not->toBeNull()
        ->and($outside->fresh()->location_id)->toBe($yard->id);
    $this->post("{$url}/items/{$items[$c->id]->id}/approve", ['reason' => 'Again'])->assertSessionHasErrors('resolution');
});

it('opens an asset from its QR label only after sign-in, and a replaced label stops working', function () {
    $asset = accountAsset();
    $this->get(p("resources/{$asset->id}"))->assertOk()->assertInertia(fn ($page) => $page->whereType('qr', 'string'));
    $token = $asset->fresh()->qr_token;
    expect($token)->toHaveLength(32)->and($token)->not->toContain('LAP')
        ->and($this->get(p("resources/{$asset->id}"))->viewData('page')['props']['qr'])->not->toContain($asset->code);

    $this->get(p("a/{$token}"))->assertRedirect(p("resources/{$asset->id}"));
    $this->get(p('a/'.str_repeat('x', 32)))->assertNotFound();

    // A label is only a pointer: someone without access is still turned away by sign-in.
    auth()->logout();
    $this->get(p("a/{$token}"))->assertRedirect();
    expect($this->get(p("a/{$token}"))->headers->get('Location'))->not->toContain("resources/{$asset->id}");

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("resources/{$asset->id}/label"))->assertSessionHasNoErrors();
    $this->get(p("a/{$token}"))->assertNotFound();
    $this->get(p('labels'))->assertOk()->assertInertia(fn ($page) => $page->has('labels', 1)->where('labels.0.code', 'LAP-01'));
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('labels'))->assertForbidden();
});

it('reminds before a document expires and keeps costs per currency', function () {
    Storage::fake('local');
    $asset = accountAsset('CAR-01', ['purchase_cost' => '20000', 'purchase_currency' => 'USD', 'acquired_on' => now()->subYear()->toDateString()]);
    $this->post(p("resources/{$asset->id}/files"), ['kind' => 'document', 'file' => UploadedFile::fake()->create('insurance.pdf', 20, 'application/pdf')])
        ->assertSessionHasNoErrors();
    $file = inTenant(fn () => WorkFile::query()->where('resource_id', $asset->id)->sole());

    $this->put(p("resource-files/{$file->id}/document"), ['doc_type' => 'insurance', 'issued_on' => now()->toDateString(), 'expires_on' => now()->subDay()->toDateString()])
        ->assertSessionHasErrors('expires_on');
    $this->put(p("resource-files/{$file->id}/document"), ['doc_type' => 'insurance', 'doc_reference' => 'POL-77', 'expires_on' => now()->addDays(40)->toDateString()])
        ->assertSessionHasNoErrors();
    $reminders = inTenant(fn () => Reminder::query()->where('subject_type', 'document')->where('subject_id', $file->id)->pluck('kind')->sort()->values()->all());
    expect($reminders)->toBe(['before', 'before', 'due']);
    $this->get(p("resources/{$asset->id}"))->assertInertia(fn ($page) => $page->where('files.0.docType', 'insurance')->where('files.0.expiry', 'valid'));

    $this->post(p("resources/{$asset->id}/expenses"), ['spent_on' => now()->toDateString(), 'category' => 'insurance', 'description' => 'Annual cover', 'amount' => '800', 'currency' => 'USD'])
        ->assertSessionHasNoErrors();
    $this->post(p("resources/{$asset->id}/expenses"), ['spent_on' => now()->toDateString(), 'category' => 'licence', 'description' => 'Road licence', 'amount' => '150000', 'currency' => 'SSP'])
        ->assertSessionHasNoErrors();
    $this->post(p("resources/{$asset->id}/expenses"), ['spent_on' => now()->addDay()->toDateString(), 'category' => 'other', 'description' => 'x', 'amount' => '1', 'currency' => 'USD'])
        ->assertSessionHasErrors('spent_on');

    $this->get(p("resources/{$asset->id}"))->assertInertia(fn ($page) => $page
        ->where('accountability.costTotals.USD.purchase', 20000)
        ->where('accountability.costTotals.USD.expenses', 800)
        ->where('accountability.costTotals.USD.total', 20800)
        ->where('accountability.costTotals.SSP.total', 150000));
    $this->get(p('reports/costs'))->assertOk()->assertInertia(fn ($page) => $page->has('rows', 1)->where('totals.SSP.expenses', 150000));

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("resources/{$asset->id}/expenses"), ['spent_on' => now()->toDateString(), 'category' => 'other', 'description' => 'x', 'amount' => '1', 'currency' => 'USD'])
        ->assertForbidden();
    $this->get(p('reports/costs'))->assertForbidden();
});
