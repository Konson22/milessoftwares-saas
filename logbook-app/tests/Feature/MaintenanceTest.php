<?php

use App\Logbook\MaintenancePlans;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MaintenancePlan;
use App\Logbook\Models\MeterEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/*
 * ADR-0034 phase 2: issues with a category, a safety restriction that
 * takes the asset out of use until someone clears it, and the parked
 * states (awaiting parts, deferred, duplicate); one maintenance record from
 * request to verified work, with separation of duties; preventive plans
 * by date or usage, one record per cycle.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

function maintenanceAsset(string $code = 'GEN-01'): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Diesel generator'])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function reportIssue(LogResource $asset, array $extra = []): LogException
{
    test()->post(p('exceptions'), ['title' => 'Oil leak', 'severity' => 'high', 'resource_id' => $asset->id, ...$extra])->assertSessionHasNoErrors();

    return inTenant(fn () => LogException::query()->latest('created_at')->latest('id')->firstOrFail());
}

it('takes an asset out of service for a safety issue until someone else clears it', function () {
    $gen = maintenanceAsset();
    $issue = reportIssue($gen, ['category' => 'leak', 'impact' => 'stopped', 'restriction' => 'out_of_service']);
    expect($issue->category)->toBe('leak')->and($gen->fresh()->operational_status)->toBe('out_of_service')
        ->and($gen->fresh()->operational_note)->toStartWith($issue->reference);

    // A restriction is about an asset.
    $this->post(p('exceptions'), ['title' => 'x', 'severity' => 'low', 'restriction' => 'restricted'])->assertSessionHasErrors('restriction');

    $url = p("exceptions/{$issue->id}");
    // Not cleared before it is fixed; out of service cannot simply wait.
    $this->post("{$url}/clear", ['clearance_note' => 'Looks fine'])->assertSessionHasErrors('clearance_note');
    $this->post("{$url}/defer", ['deferred_until' => now()->addWeek()->toDateString(), 'reason' => 'Busy'])->assertSessionHasErrors('deferred_until');

    $this->post("{$url}/resolve", ['resolution_notes' => 'Seal replaced'])->assertSessionHasNoErrors();
    expect($gen->fresh()->operational_status)->toBe('out_of_service');
    // Whoever fixed it does not also clear it, and it does not close while it restricts.
    $this->post("{$url}/clear", ['clearance_note' => 'Checked'])->assertSessionHasErrors('clearance_note');

    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post("{$url}/close")->assertSessionHasErrors('exception');
    $this->post("{$url}/clear", ['clearance_note' => 'Ran 30 minutes, no leak'])->assertSessionHasNoErrors();
    expect($gen->fresh()->operational_status)->toBe('available');
    $this->post("{$url}/close")->assertSessionHasNoErrors();
    expect($issue->fresh()->status)->toBe('closed');

    // Reopened: the restriction comes back.
    as_($this->team['manager'], 'logbook_manager');
    $this->post("{$url}/reopen", ['reason' => 'Leaking again'])->assertSessionHasNoErrors();
    expect($gen->fresh()->operational_status)->toBe('out_of_service')->and($issue->fresh()->cleared_at)->toBeNull();
});

it('lifts only what issues put on an asset, and never touches an inactive one', function () {
    $gen = maintenanceAsset();
    $this->put(p("resources/{$gen->id}/operational-status"), ['operational_status' => 'restricted', 'operational_note' => 'Day shift only'])->assertSessionHasNoErrors();
    $issue = reportIssue($gen, ['restriction' => 'out_of_service']);
    expect($gen->fresh()->operational_status)->toBe('out_of_service');
    $this->post(p("exceptions/{$issue->id}/resolve"), ['resolution_notes' => 'Fixed'])->assertSessionHasNoErrors();
    as_($this->team['reviewer'], 'logbook_reviewer');
    $this->post(p("exceptions/{$issue->id}/clear"), ['clearance_note' => 'Checked'])->assertSessionHasNoErrors();
    // The issue's restriction is lifted; the note was the issue's, so the asset is available.
    expect($gen->fresh()->operational_status)->toBe('available');

    // An inactive asset stays inactive whatever issues do.
    as_($this->team['manager'], 'logbook_manager');
    $this->put(p("resources/{$gen->id}/operational-status"), ['operational_status' => 'inactive', 'operational_note' => 'Stored'])->assertSessionHasNoErrors();
    reportIssue($gen, ['restriction' => 'restricted']);
    expect($gen->fresh()->operational_status)->toBe('inactive');
});

it('parks issues awaiting parts or deferred, and marks duplicates', function () {
    $gen = maintenanceAsset();
    $first = reportIssue($gen);
    $second = reportIssue($gen, ['title' => 'Oil on the floor', 'restriction' => 'restricted']);
    expect($gen->fresh()->operational_status)->toBe('restricted');

    $this->post(p("exceptions/{$first->id}/awaiting-parts"), ['reason' => 'Seal ordered'])->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe('awaiting_parts')->and($first->fresh()->isOpen())->toBeTrue();
    $this->post(p("exceptions/{$first->id}/start"))->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe('in_progress');

    $this->post(p("exceptions/{$first->id}/defer"), ['deferred_until' => now()->subDay()->toDateString(), 'reason' => 'x'])->assertSessionHasErrors('deferred_until');
    $this->post(p("exceptions/{$first->id}/defer"), ['deferred_until' => now()->addMonth()->toDateString(), 'reason' => 'Next service'])->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe('deferred');

    // The second is the same problem: kept, linked, and it no longer restricts.
    $this->post(p("exceptions/{$second->id}/duplicate"), ['duplicate_of_id' => $second->id])->assertSessionHasErrors('duplicate_of_id');
    $this->post(p("exceptions/{$second->id}/duplicate"), ['duplicate_of_id' => $first->id])->assertSessionHasNoErrors();
    expect($second->fresh()->status)->toBe('duplicate')->and($second->fresh()->duplicate_of_id)->toBe($first->id)
        ->and($gen->fresh()->operational_status)->toBe('available');

    $this->get(p('exceptions?status=deferred'))->assertInertia(fn ($page) => $page->has('exceptions.data', 1));
    $this->get(p('exceptions'))->assertInertia(fn ($page) => $page->has('exceptions.data', 1)->where('counts.duplicate', 1));
});

it('runs a maintenance request through approval, work order and verification by others', function () {
    $gen = maintenanceAsset();
    $issue = reportIssue($gen);
    $tech = $this->team['writer'];

    // A contributor does not request maintenance; a technician does, and does not approve.
    as_($tech, 'logbook_contributor');
    $this->post(p('maintenance'), ['resource_id' => $gen->id, 'title' => 'Replace seal'])->assertForbidden();
    as_($tech, 'logbook_technician');
    $this->post(p('maintenance'), ['resource_id' => $gen->id, 'title' => 'Check belts'])->assertSessionHasNoErrors();
    $belts = inTenant(fn () => Maintenance::query()->sole());
    $this->post(p("maintenance/{$belts->id}/approve"))->assertForbidden();

    // The manager asks for the repair of the issue; a supervisor approves it.
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('maintenance'), ['resource_id' => $gen->id, 'title' => 'x', 'issue_ids' => [$belts->id]])->assertSessionHasErrors('issue_ids');
    $this->post(p('maintenance'), ['resource_id' => $gen->id, 'title' => 'Replace seal', 'issue_ids' => [$issue->id], 'take_out_of_service' => true])
        ->assertSessionHasNoErrors();
    $record = inTenant(fn () => Maintenance::query()->where('title', 'Replace seal')->sole());
    expect($record->reference)->toStartWith('MR-')->and($record->status)->toBe('requested');
    $url = p("maintenance/{$record->id}");
    as_($this->team['reviewer'], 'logbook_supervisor');
    $this->post("{$url}/approve", ['decision_note' => 'Go ahead'])->assertSessionHasNoErrors();
    $this->post("{$url}/assign", [])->assertSessionHasErrors('assignee_id');
    $this->post("{$url}/assign", ['assignee_id' => $tech->id, 'due_on' => now()->addDays(2)->toDateString()])->assertSessionHasNoErrors();
    expect($record->fresh()->status)->toBe('assigned');

    as_($tech, 'logbook_technician');
    $this->post("{$url}/start")->assertSessionHasNoErrors();
    expect($gen->fresh()->operational_status)->toBe('under_maintenance');
    $this->post("{$url}/complete", ['work_done' => 'Seal replaced', 'cost' => '45', 'cost_currency' => ''])->assertSessionHasErrors('cost_currency');
    $this->post("{$url}/complete", ['work_done' => 'Seal replaced', 'parts_used' => 'Seal kit', 'labour_hours' => '1.5', 'cost' => '45.50', 'cost_currency' => 'usd'])
        ->assertSessionHasNoErrors();
    $record->refresh();
    expect($record->status)->toBe('completed')->and($record->cost)->toBe('45.50')->and($record->cost_currency)->toBe('USD');
    // Still under maintenance until it is verified, and not verified by the technician.
    expect($gen->fresh()->operational_status)->toBe('under_maintenance');
    $this->post("{$url}/verify")->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->post("{$url}/send-back", ['verification_note' => 'Still dripping'])->assertSessionHasNoErrors();
    expect($record->fresh()->status)->toBe('in_progress');
    as_($tech, 'logbook_technician');
    $this->post("{$url}/complete", ['work_done' => 'Seal and gasket replaced'])->assertSessionHasNoErrors();
    as_($this->team['manager'], 'logbook_manager');
    $this->post("{$url}/verify", ['verification_note' => 'Dry after an hour'])->assertSessionHasNoErrors();

    expect($record->fresh()->status)->toBe('verified')
        ->and($issue->fresh()->status)->toBe('resolved')
        ->and($issue->fresh()->resolution_notes)->toContain($record->reference)
        ->and($gen->fresh()->operational_status)->toBe('available');
    $actions = inTenant(fn () => AuditEvent::query()->where('subject_type', 'maintenance')->where('subject_id', $record->id)->pluck('action')->all());
    expect($actions)->toContain('maintenance.requested', 'maintenance.approved', 'maintenance.assigned', 'maintenance.started', 'maintenance.sent_back', 'maintenance.verified');

    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('maintenance/show')->where('record.status', 'verified')->has('record.issues', 1));
    $this->get(p('maintenance?tab=done'))->assertInertia(fn ($page) => $page->has('records.data', 1));
});

it('never lets the requester approve, nor whoever completed the work verify it', function () {
    $gen = maintenanceAsset();
    $this->post(p('maintenance'), ['resource_id' => $gen->id, 'title' => 'Service'])->assertSessionHasNoErrors();
    $record = inTenant(fn () => Maintenance::query()->sole());
    $url = p("maintenance/{$record->id}");
    $this->post("{$url}/approve")->assertSessionHasErrors('decision_note');

    test()->actingAsMember('acme', rolePermissions('logbook_supervisor'), user: $this->team['reviewer']);
    Cache::flush();
    $this->post("{$url}/approve")->assertSessionHasNoErrors();
    $this->post("{$url}/assign", ['provider' => 'Perkins dealer'])->assertSessionHasNoErrors();
    $this->post("{$url}/complete", ['work_done' => 'Full service'])->assertSessionHasNoErrors();
    $this->post("{$url}/verify")->assertSessionHasErrors('verification_note');

    as_($this->team['manager'], 'logbook_manager');
    $this->post("{$url}/verify")->assertSessionHasNoErrors();
    // A rejected request says why.
    $this->post(p('maintenance'), ['resource_id' => $gen->id, 'title' => 'Paint'])->assertSessionHasNoErrors();
    $second = inTenant(fn () => Maintenance::query()->where('title', 'Paint')->sole());
    as_($this->team['reviewer'], 'logbook_supervisor');
    $this->post(p("maintenance/{$second->id}/reject"), [])->assertSessionHasErrors('decision_note');
    $this->post(p("maintenance/{$second->id}/reject"), ['decision_note' => 'Not needed'])->assertSessionHasNoErrors();
    expect($second->fresh()->status)->toBe('rejected');
});

it('opens one preventive record per due cycle, by date or by usage', function () {
    $gen = maintenanceAsset();
    $this->post(p("resources/{$gen->id}/maintenance-plans"), ['title' => 'Monthly check'])->assertSessionHasErrors('interval_days');
    $this->post(p("resources/{$gen->id}/maintenance-plans"), [
        'title' => 'Monthly check', 'interval_days' => 30, 'lead_days' => 3, 'last_done_on' => now()->subDays(40)->toDateString(),
    ])->assertSessionHasNoErrors();
    // Hours: serviced at 250 h, every 250 h; the meter now reads 520 h.
    $this->post(p("resources/{$gen->id}/meter-events"), ['measure' => 'hour_meter', 'kind' => 'corrected', 'reading' => 520, 'occurred_at' => now()->subHour()->format('Y-m-d\TH:i'), 'reason' => 'Read on site'])
        ->assertSessionHasNoErrors();
    $this->post(p("resources/{$gen->id}/maintenance-plans"), [
        'title' => '250 h service', 'interval_usage' => 250, 'usage_measure' => 'hour_meter', 'last_done_reading' => 250, 'take_out_of_service' => true,
    ])->assertSessionHasNoErrors();
    // Not due yet: in 90 days.
    $this->post(p("resources/{$gen->id}/maintenance-plans"), ['title' => 'Quarterly', 'interval_days' => 90])->assertSessionHasNoErrors();

    $opened = inTenant(fn () => MaintenancePlans::generate());
    expect($opened)->toBe(2)->and(inTenant(fn () => MaintenancePlans::generate()))->toBe(0);
    $records = inTenant(fn () => Maintenance::query()->orderBy('title')->get());
    expect($records->pluck('title')->all())->toBe(['250 h service', 'Monthly check'])
        ->and($records->pluck('status')->unique()->all())->toBe(['approved'])
        ->and($records->pluck('kind')->unique()->all())->toBe(['preventive'])
        ->and($records[0]->take_out_of_service)->toBeTrue();

    // Verified at 530 h: the next cycle counts from there.
    $hours = $records[0];
    $url = p("maintenance/{$hours->id}");
    $this->post("{$url}/assign", ['assignee_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    $this->post("{$url}/complete", ['work_done' => 'Oil and filters', 'reading' => 530, 'reading_measure' => 'hour_meter'])->assertSessionHasNoErrors();
    as_($this->team['reviewer'], 'logbook_supervisor');
    $this->post("{$url}/verify")->assertSessionHasNoErrors();
    $plan = inTenant(fn () => MaintenancePlan::query()->where('title', '250 h service')->sole());
    expect((float) $plan->last_done_reading)->toBe(530.0)->and($plan->last_done_on->toDateString())->toBe(CarbonImmutable::today()->toDateString());
    expect(inTenant(fn () => MaintenancePlans::generate()))->toBe(0);

    // A cancelled preventive record skips its cycle instead of coming back tomorrow.
    as_($this->team['manager'], 'logbook_manager');
    $monthly = $records[1];
    $this->post(p("maintenance/{$monthly->id}/cancel"), ['cancelled_reason' => 'Done last week by the dealer'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => MaintenancePlans::generate()))->toBe(0);

    $this->get(p("resources/{$gen->id}"))->assertInertia(fn ($page) => $page->has('maintenance.plans', 3)->has('maintenance.records', 2));
    expect(inTenant(fn () => MeterEvent::query()->count()))->toBe(1);
});
