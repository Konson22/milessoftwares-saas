<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use Illuminate\Support\Facades\Cache;

/*
 * ADR-0040 O1 (brief §3–§8, §23, §27): the organization lives in the Asset
 * app — Central's branches and departments copied once with their ids, one
 * main branch, offices and stores in branches, staff apart from logins,
 * member reach set here, and staff moves that never move assets.
 */

const ORG_CENTRAL_DEPT = '01a1f5aa-0000-7000-8000-00000000e001';

beforeEach(function () {
    $this->team = team();
    $this->centralBranch = $this->platform()->branch('acme', 'Juba');
    $this->platform()->departments['acme'] = [
        ['id' => ORG_CENTRAL_DEPT, 'branch_id' => $this->centralBranch, 'parent_department_id' => null, 'name' => 'ICT', 'code' => 'ICT', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
});

function orgBranch(string $name, string $code): Branch
{
    test()->post(p('organization/branches'), ['name' => $name, 'code' => $code, 'city' => $name])->assertRedirect();

    return inTenant(fn () => Branch::query()->where('code', $code)->sole());
}

it('copies Central branches and departments once, with their ids, and keeps exactly one main branch', function () {
    $this->get(p('organization/branches'))->assertOk()->assertInertia(fn ($page) => $page->has('branches', 1)->where('branches.0.isMain', true));
    $juba = inTenant(fn () => Branch::query()->sole());
    expect($juba->id)->toBe($this->centralBranch)
        ->and(inTenant(fn () => OrgDepartment::query()->sole()->id))->toBe(ORG_CENTRAL_DEPT);

    // Departments are the app's own now: added and renamed here, nothing sent to Central.
    $this->post(p('departments'), ['name' => 'Logistics'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => OrgDepartment::query()->count()))->toBe(2);

    $wau = orgBranch('Wau', 'WAU');
    $this->post(p('organization/branches'), ['name' => 'Again', 'code' => 'WAU'])->assertSessionHasErrors('code');
    $this->post(p("organization/branches/{$wau->id}/main"))->assertSessionHasNoErrors();
    expect(inTenant(fn () => Branch::query()->where('is_main', true)->pluck('id')->all()))->toBe([$wau->id]);
    // The main branch stays active.
    $this->put(p("organization/branches/{$wau->id}"), ['name' => 'Wau', 'code' => 'WAU', 'status' => 'closed'])->assertSessionHasErrors('status');
    $this->get(p("organization/branches/{$wau->id}"))->assertOk()->assertInertia(fn ($page) => $page->component('organization/branch')->where('branch.isMain', true));
});

it('keeps offices and stores in branches and staff apart from logins; moving staff moves no asset', function () {
    $this->get(p('organization/branches'))->assertOk();
    $juba = inTenant(fn () => Branch::query()->sole());
    $wau = orgBranch('Wau', 'WAU');

    $this->post(p('organization/office'), ['name' => 'Finance office', 'branch_id' => $juba->id, 'office_type' => 'finance', 'floor' => '2'])->assertSessionHasNoErrors();
    $this->post(p('organization/office'), ['name' => 'Wau office', 'branch_id' => $wau->id])->assertSessionHasNoErrors();
    $this->post(p('organization/store'), ['name' => 'Main ICT store', 'branch_id' => $juba->id])->assertSessionHasNoErrors();
    $this->post(p('organization/store'), ['name' => 'Nowhere'])->assertSessionHasErrors('branch_id');
    [$finance, $wauOffice, $store] = inTenant(fn () => [
        Location::query()->where('name', 'Finance office')->sole(), Location::query()->where('name', 'Wau office')->sole(), Location::query()->where('kind', 'store')->sole(),
    ]);
    expect([$finance->kind, $finance->office_type, $store->kind])->toBe(['office', 'finance', 'store']);
    $this->get(p('organization/office'))->assertInertia(fn ($page) => $page->has('places', 2));

    $this->post(p('organization/staff'), ['name' => 'Akol Finance', 'employee_id' => 'E-1', 'branch_id' => $juba->id, 'office_id' => $wauOffice->id, 'employment_status' => 'active'])
        ->assertSessionHasErrors('office_id');
    $this->post(p('organization/staff'), ['name' => 'Akol Finance', 'employee_id' => 'E-1', 'branch_id' => $juba->id, 'office_id' => $finance->id, 'job_title' => 'Finance officer', 'employment_status' => 'active'])
        ->assertSessionHasNoErrors();
    $akol = inTenant(fn () => Person::query()->where('employee_id', 'E-1')->sole());
    expect($akol->user_id)->toBeNull()->and($akol->office_id)->toBe($finance->id);

    // A laptop goes to Akol at the finance office.
    $this->post(p('resources'), ['code' => 'ORG-L1', 'name' => 'Laptop', 'type' => 'Laptop', 'location_id' => $finance->id])->assertSessionHasNoErrors();
    $laptop = inTenant(fn () => LogResource::query()->where('code', 'ORG-L1')->sole());
    expect($laptop->branch_id)->toBe(inTenant(fn () => Branch::query()->where('is_main', true)->value('id')));
    $this->post(p("resources/{$laptop->id}/custodian"), ['target_type' => 'person', 'target_id' => $akol->id])->assertSessionHasNoErrors();

    // Akol moves to Wau: recorded, the laptop stays where it is until moved.
    $this->put(p("organization/staff/{$akol->id}"), ['name' => 'Akol Finance', 'employee_id' => 'E-1', 'branch_id' => $wau->id, 'office_id' => $wauOffice->id, 'employment_status' => 'active'])
        ->assertSessionHasNoErrors();
    expect(inTenant(fn () => $laptop->fresh()->location_id))->toBe($finance->id)
        ->and(inTenant(fn () => $laptop->fresh()->branch_id))->toBe($juba->id)
        ->and(inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $laptop->id)->sole()->person_id))->toBe($akol->id)
        ->and(inTenant(fn () => AuditEvent::query()->where('action', 'person.moved')->count()))->toBe(1);

    // Resigned: nothing new is allocated, and the laptop shows as theirs to return.
    $this->put(p("organization/staff/{$akol->id}"), ['name' => 'Akol Finance', 'employee_id' => 'E-1', 'branch_id' => $wau->id, 'employment_status' => 'resigned'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'ORG-L2', 'name' => 'Laptop 2', 'type' => 'Laptop'])->assertSessionHasNoErrors();
    $second = inTenant(fn () => LogResource::query()->where('code', 'ORG-L2')->sole());
    $this->post(p("resources/{$second->id}/custodian"), ['target_type' => 'person', 'target_id' => $akol->id])->assertSessionHasErrors('target_id');
    $this->get(p('organization/staff?status=resigned'))->assertInertia(fn ($page) => $page->has('staff', 1)->where('staff.0.assets', 1));
});

it('limits members to the branches and offices set for them here', function () {
    $this->get(p('organization/branches'))->assertOk();
    $juba = inTenant(fn () => Branch::query()->sole());
    $wau = orgBranch('Wau', 'WAU');
    foreach ([['ORG-J', $juba], ['ORG-W', $wau]] as [$code, $branch]) {
        $this->post(p('resources'), ['code' => $code, 'name' => $code, 'type' => 'Laptop', 'branch_id' => $branch->id])->assertSessionHasNoErrors();
    }
    [$j, $w] = inTenant(fn () => [LogResource::query()->where('code', 'ORG-J')->sole(), LogResource::query()->where('code', 'ORG-W')->sole()]);

    $officer = test()->platformUser(['name' => 'Wau administrator']);
    test()->actingAsMember('acme', rolePermissions('logbook_branch_administrator'), user: $officer);
    $this->get(p('resources'))->assertOk();
    as_($this->team['manager'], 'logbook_manager');
    $this->put(p("organization/access/{$officer->id}"), ['scopes' => [['type' => 'branch', 'id' => $wau->id]]])->assertSessionHasNoErrors();

    test()->actingAsMember('acme', rolePermissions('logbook_branch_administrator'), user: $officer);
    Cache::flush();
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->where('resources', fn ($rows) => collect($rows)->pluck('code')->all() === ['ORG-W']));
    $this->get(p("resources/{$j->id}"))->assertNotFound();
    $this->get(p("resources/{$w->id}"))->assertOk();
    // A branch administrator manages their branch's offices, not other branches, not branches themselves.
    $this->post(p('organization/office'), ['name' => 'Wau store room', 'branch_id' => $wau->id])->assertSessionHasNoErrors();
    $this->post(p('organization/office'), ['name' => 'Juba room', 'branch_id' => $juba->id])->assertForbidden();
    $this->post(p('organization/branches'), ['name' => 'Rumbek', 'code' => 'RBK'])->assertForbidden();
    $this->post(p('resources'), ['code' => 'ORG-X', 'name' => 'X', 'type' => 'Laptop', 'branch_id' => $juba->id])->assertSessionHasErrors('branch_id');
    $this->get(p("organization/branches/{$juba->id}"))->assertNotFound();
    $this->get(p('organization/access'))->assertForbidden();

    // Cleared: their roles decide again (workspace-wide here).
    as_($this->team['manager'], 'logbook_manager');
    $this->put(p("organization/access/{$officer->id}"), ['scopes' => []])->assertSessionHasNoErrors();
    test()->actingAsMember('acme', rolePermissions('logbook_branch_administrator'), user: $officer);
    $this->get(p("resources/{$j->id}"))->assertOk();
});
