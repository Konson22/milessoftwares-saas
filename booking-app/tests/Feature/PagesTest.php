<?php

use App\Models\Department;
use App\Models\Resource;

/*
 * Every screen opens for the roles that may use it, and is refused to those
 * who may not. The server decides: hidden menu items are not the control.
 */

it('opens every page for an administrator', function () {
    $admin = $this->userWithRole('administrator');
    $room = Resource::factory()->create();
    $department = Department::query()->create(['name' => 'Finance', 'code' => 'FIN']);
    $this->actingAs($admin);

    $pages = [
        '/' => 'dashboard',
        '/calendar' => 'calendar/index',
        '/bookings' => 'bookings/index',
        '/my-bookings' => 'bookings/mine',
        '/bookings/create' => 'bookings/form',
        '/approvals' => 'approvals/index',
        '/resources' => 'resources/index',
        '/resources/create' => 'resources/form',
        "/resources/{$room->id}" => 'resources/show',
        "/resources/{$room->id}/edit" => 'resources/form',
        '/resource-types' => 'resources/types',
        '/departments' => 'departments/index',
        "/departments/{$department->id}" => 'departments/show',
        '/people' => 'people/index',
        "/people/{$admin->id}" => 'people/show',
        '/reports' => 'reports/index',
        '/audit' => 'audit/index',
        '/notifications' => 'notifications/index',
        '/settings' => 'settings/edit',
        '/profile' => 'profile/edit',
    ];

    foreach ($pages as $url => $component) {
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component($component));
    }

    foreach (['summary', 'utilization', 'departments', 'users', 'operations', 'history'] as $type) {
        $this->get("/reports?type={$type}")->assertOk();
    }
});

it('gives staff their own screens and refuses the management ones', function () {
    $staff = $this->userWithRole('staff');
    $this->actingAs($staff);

    foreach (['/', '/calendar', '/my-bookings', '/bookings/create', '/resources', '/notifications', '/profile', '/reports'] as $url) {
        $this->get($url)->assertOk();
    }

    foreach (['/bookings', '/approvals', '/people', '/audit', '/settings', '/resource-types', '/resources/create'] as $url) {
        $this->get($url)->assertForbidden();
    }
});

it('shows staff the staff dashboard and managers the operations dashboard', function () {
    $this->actingAs($this->userWithRole('staff'))->get('/')
        ->assertInertia(fn ($page) => $page->where('mode', 'staff'));

    $manager = $this->userWithRole('resource_manager');
    resourceManagedBy($manager);
    $this->actingAs($manager)->get('/')
        ->assertInertia(fn ($page) => $page->where('mode', 'operations'));
});

it('keeps guests to read-only occupancy', function () {
    $guest = $this->userWithRole('guest');
    $this->actingAs($guest);

    $this->get('/calendar')->assertOk();
    $this->get('/bookings/create')->assertForbidden();
    $this->post('/bookings', bookingPayload(Resource::factory()->create()))->assertForbidden();
});

it('serves the calendar feed and the combined resource schedule as JSON', function () {
    $this->actingAs($this->userWithRole('staff'));
    Resource::factory()->create();

    $this->getJson('/calendar/events?start='.futureDate().'T00:00:00Z&end='.futureDate(14).'T00:00:00Z')->assertOk()->assertJsonIsArray();
    $this->getJson('/calendar/schedule?date='.futureDate())->assertOk()->assertJsonStructure(['date', 'resources']);
});
