<?php

use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\ReportCenter;
use Illuminate\Support\Facades\Cache;

/*
 * ADR-0039 D3/D4 (brief §25; acceptance scenario 17 exports): the reporting
 * centre lists every report; each pages, filters and exports to CSV, Excel
 * and PDF, audited, inside the member's branch reach; transfer and
 * maintenance lists follow the same reach.
 */

const RC_JUBA = '01a1f5aa-0000-7000-8000-00000000d001';
const RC_WAU = '01a1f5aa-0000-7000-8000-00000000d002';

beforeEach(function () {
    $this->team = team();
    $this->juba = $this->platform()->branch('acme', 'Juba');
    $this->wau = $this->platform()->branch('acme', 'Wau');
    $this->platform()->departments['acme'] = [
        ['id' => RC_JUBA, 'branch_id' => $this->juba, 'parent_department_id' => null, 'name' => 'Juba ICT', 'code' => 'JIC', 'status' => 'active'],
        ['id' => RC_WAU, 'branch_id' => $this->wau, 'parent_department_id' => null, 'name' => 'Wau ICT', 'code' => 'WIC', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
    $this->store = inTenant(fn () => Location::query()->create(['name' => 'Store']));
    foreach ([['RC-J1', RC_JUBA], ['RC-W1', RC_WAU]] as [$code, $dept]) {
        $this->post(p('resources'), ['code' => $code, 'name' => "{$code} laptop", 'type' => 'Laptop', 'department_id' => $dept, 'warranty_expires_on' => now()->addMonth()->toDateString()])
            ->assertSessionHasNoErrors();
    }
    $this->j = inTenant(fn () => LogResource::query()->where('code', 'RC-J1')->sole());
    $this->w = inTenant(fn () => LogResource::query()->where('code', 'RC-W1')->sole());
    $this->post(p("resources/{$this->j->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id, 'allocation_type' => 'temporary', 'expected_return_on' => now()->addDay()->toDateString()])->assertSessionHasNoErrors();
    $this->post(p("resources/{$this->w->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['other']->id])->assertSessionHasNoErrors();
});

it('lists every report and opens each one', function () {
    $this->get(p('reports/center'))->assertOk()->assertInertia(fn ($page) => $page->component('reports/center')
        ->where('groups', fn ($g) => collect($g)->flatten(1)->count() === count(ReportCenter::reports())));
    foreach (array_keys(ReportCenter::reports()) as $key) {
        $this->get(p("reports/center/{$key}"))->assertOk();
    }
    $this->get(p('reports/center/current_allocations'))->assertInertia(fn ($page) => $page->where('total', 2));
    $this->get(p('reports/center/nope'))->assertNotFound();
});

it('exports CSV, Excel and PDF, audited, within the branch reach (scenario 17)', function () {
    $csv = $this->get(p('reports/center/current_allocations.csv'))->assertOk()->streamedContent();
    expect($csv)->toContain('RC-J1')->toContain('RC-W1');
    $xlsx = $this->get(p('reports/center/warranty_expiry.xlsx'))->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->streamedContent();
    expect(substr($xlsx, 0, 2))->toBe('PK');
    $this->get(p('reports/center/outstanding_returns.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'report.exported')->count()))->toBe(3);

    // A Juba officer sees and exports Juba only.
    test()->actingAsMember('acme', [...rolePermissions('logbook_ict_officer'), 'logbook.reports.export'], user: test()->platformUser(['name' => 'Juba officer']), branch: $this->juba);
    Cache::flush();
    $csv = $this->get(p('reports/center/current_allocations.csv'))->assertOk()->streamedContent();
    expect($csv)->toContain('RC-J1')->not->toContain('RC-W1');

    // Readers without export rights read but do not export.
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: test()->platformUser(['name' => 'Approver']));
    $this->get(p('reports/center/current_allocations'))->assertOk();
    $this->get(p('reports/center/current_allocations.csv'))->assertForbidden();
});

it('scopes transfer and maintenance lists by branch, keeping what is yours', function () {
    $this->post(p("resources/{$this->w->id}/transfers"), ['to_location_id' => $this->store->id, 'reason' => 'Store'])->assertSessionHasNoErrors();
    $this->post(p('maintenance'), ['resource_id' => $this->w->id, 'title' => 'Wau fan'])->assertSessionHasNoErrors();

    test()->actingAsMember('acme', rolePermissions('logbook_ict_officer'), user: test()->platformUser(['name' => 'Juba officer']), branch: $this->juba);
    Cache::flush();
    $this->get(p('transfers?tab=any'))->assertInertia(fn ($page) => $page->has('transfers.data', 0));
    $this->get(p('maintenance'))->assertOk();
    $t = inTenant(fn () => AssetTransfer::query()->sole());
    $this->post(p("transfers/{$t->id}/approve"))->assertNotFound();
});
