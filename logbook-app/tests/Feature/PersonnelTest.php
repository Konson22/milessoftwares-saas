<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Person;

/*
 * Personnel profiles (ADR-0033 D1): people managers keep a profile for
 * every person at work, with or without an account. Departments and
 * positions are Central's; profiles are never deleted.
 */

const OPS_DEPARTMENT = '01a1f5aa-0000-7000-8000-0000000000d1';
const YARD_DEPARTMENT = '01a1f5aa-0000-7000-8000-0000000000d2';
const DRIVER_POSITION = '01a1f5aa-0000-7000-8000-0000000000e1';

beforeEach(function () {
    $this->manager = actingAsRole('logbook_manager', name: 'Mary Manager');
    $this->platform()->departments['acme'] = [
        ['id' => OPS_DEPARTMENT, 'branch_id' => null, 'parent_department_id' => null, 'name' => 'Operations', 'code' => 'OPS', 'status' => 'active'],
        ['id' => YARD_DEPARTMENT, 'branch_id' => null, 'parent_department_id' => null, 'name' => 'Yard', 'code' => 'YRD', 'status' => 'active'],
    ];
    $this->platform()->positions['acme'] = [
        ['id' => DRIVER_POSITION, 'department_id' => OPS_DEPARTMENT, 'title' => 'Driver', 'code' => 'DRV', 'status' => 'active'],
    ];
});

it('adds a person without a login, with a Central department and position', function () {
    $this->post(p('people/profiles'), [
        'name' => 'Deng Driver', 'employee_id' => 'E-104', 'department_id' => OPS_DEPARTMENT,
        'position_id' => DRIVER_POSITION, 'employment_status' => 'active',
    ])->assertRedirect();

    $person = Person::query()->sole();
    expect($person->name)->toBe('Deng Driver')
        ->and($person->user_id)->toBeNull()
        ->and($person->hasAccount())->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'person.created')->count())->toBe(1);

    $this->get(p('people/profiles/'.$person->id))->assertOk()->assertInertia(fn ($page) => $page
        ->component('people/show')
        ->where('person.department', 'Operations')
        ->where('person.position', 'Driver')
        ->where('person.hasAccount', false)
        ->where('counts.entries', 0));
});

it('refuses unknown departments, unknown positions and a duplicate employee id', function () {
    Person::query()->create(['name' => 'First', 'employee_id' => 'E-1', 'employment_status' => 'active']);

    $this->post(p('people/profiles'), [
        'name' => 'Second', 'employee_id' => 'E-1', 'department_id' => '01a1f5aa-0000-7000-8000-0000000000ff',
        'position_id' => '01a1f5aa-0000-7000-8000-0000000000fe', 'employment_status' => 'active',
    ])->assertSessionHasErrors(['employee_id', 'department_id', 'position_id']);

    expect(Person::query()->count())->toBe(1);
});

it('records a department move and refuses a supervisor loop', function () {
    $boss = Person::query()->create(['name' => 'Boss', 'employment_status' => 'active']);
    $worker = Person::query()->create(['name' => 'Worker', 'department_id' => OPS_DEPARTMENT, 'supervisor_id' => $boss->id, 'employment_status' => 'active']);

    $this->put(p('people/profiles/'.$worker->id), [
        'name' => 'Worker', 'department_id' => YARD_DEPARTMENT, 'supervisor_id' => $boss->id, 'employment_status' => 'on_leave',
    ])->assertSessionHasNoErrors();

    $moved = AuditEvent::query()->where('action', 'person.department_changed')->sole();
    expect($moved->details)->toMatchArray(['from' => 'Operations', 'to' => 'Yard'])
        ->and(AuditEvent::query()->where('action', 'person.status_changed')->count())->toBe(1);

    // The boss cannot report to the worker who reports to them.
    $this->put(p('people/profiles/'.$boss->id), [
        'name' => 'Boss', 'supervisor_id' => $worker->id, 'employment_status' => 'active',
    ])->assertSessionHasErrors('supervisor_id');
});

it('opens a member profile once and links an account to a person without one', function () {
    $sub = '01a1f5aa-0000-7000-8000-0000000000a1';
    $this->platform()->workspaceMembers['acme'] = [
        ['membership_id' => '01a1f5aa-0000-7000-8000-000000000001', 'sub' => $sub, 'name' => 'Ann Account', 'sign_in_name' => 'ann@example.test', 'is_owner' => false],
        ['membership_id' => '01a1f5aa-0000-7000-8000-000000000002', 'sub' => '01a1f5aa-0000-7000-8000-0000000000a2', 'name' => 'Ben New', 'sign_in_name' => 'ben', 'is_owner' => false],
    ];

    $this->post(p('people/profiles/member'), ['user_id' => $sub])->assertRedirect();
    $this->post(p('people/profiles/member'), ['user_id' => $sub])->assertRedirect();
    expect(Person::query()->where('user_id', $sub)->count())->toBe(1);

    $staff = Person::query()->create(['name' => 'Ben', 'employment_status' => 'active']);
    // An account with its own profile is not moved onto another one.
    $this->post(p('people/profiles/'.$staff->id.'/link'), ['user_id' => $sub])->assertSessionHasErrors('user_id');
    $this->post(p('people/profiles/'.$staff->id.'/link'), ['user_id' => '01a1f5aa-0000-7000-8000-0000000000a2'])->assertSessionHasNoErrors();
    expect($staff->fresh()->user_id)->toBe('01a1f5aa-0000-7000-8000-0000000000a2');
});

it('keeps profiles away from people without the people permission', function () {
    $person = Person::query()->create(['name' => 'Deng', 'employment_status' => 'active']);
    actingAsRole('logbook_contributor', name: 'Carl Contributor');

    $this->get(p('people/profiles/'.$person->id))->assertForbidden();
    $this->post(p('people/profiles'), ['name' => 'X', 'employment_status' => 'active'])->assertForbidden();
    $this->put(p('people/profiles/'.$person->id), ['name' => 'Y', 'employment_status' => 'left'])->assertForbidden();
    expect($person->fresh()->name)->toBe('Deng');
});

it('lists people without a login on the People page', function () {
    Person::query()->create(['name' => 'Gina Guard', 'department_id' => YARD_DEPARTMENT, 'employment_status' => 'active']);

    $this->get(p('people'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('people/index')
        ->has('staff', 1)
        ->where('staff.0.name', 'Gina Guard')
        ->where('staff.0.department', 'Yard'));
});
