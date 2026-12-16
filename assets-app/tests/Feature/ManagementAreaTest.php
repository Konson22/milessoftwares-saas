<?php

/*
 * The Management area (lib/navigation managementNavigation): moving its
 * links out of the daily areas changed no access. Its admin pages stay
 * closed to contributors and open to administrators, and the menu's
 * organization flag comes from Organization::reachesArea.
 */

const MANAGEMENT_ADMIN_PAGES = [
    'resources/classification',
    'labels',
    'resources/booking-rules',
    'approval-rules',
    'assignments',
    'people',
    'organization/access',
    'backups',
    'audit',
];

it('keeps the management pages closed to contributors', function () {
    actingAsRole('assets_contributor');

    foreach (MANAGEMENT_ADMIN_PAGES as $page) {
        expect($this->get(p($page))->status())->toBe(403, $page);
    }
});

it('opens every management page to administrators', function () {
    actingAsRole('assets_administrator');

    foreach ([...MANAGEMENT_ADMIN_PAGES, 'resources/templates', 'imports', 'allocation-rules', 'shifts'] as $page) {
        expect($this->get(p($page))->status())->toBe(200, $page);
    }
});

it('tells the menu who reaches the organization area', function () {
    actingAsRole('assets_viewer');
    $this->get(p())->assertInertia(fn ($page) => $page->where('access.permissions', fn ($p) => collect($p)->contains('area.organization')));

    actingAsRole('assets_contributor');
    $this->get(p())->assertInertia(fn ($page) => $page->where('access.permissions', fn ($p) => ! collect($p)->contains('area.organization')));
});
