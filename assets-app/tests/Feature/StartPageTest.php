<?php

/*
 * {workspace}/assets is the asset overview. The organization dashboard sits at
 * resources/overview for whoever reaches the organization, and sends everyone
 * else straight to Management.
 */

it('opens the asset overview at the front door', function () {
    test()->actingAsMember('acme', ['assets.view', 'assets.organization.manage']);

    $this->get(p())->assertOk()->assertInertia(fn ($page) => $page->component('resources/overview'));
    $this->get(p('resources/overview'))->assertOk()->assertInertia(fn ($page) => $page->component('organization/dashboard'));
    $this->get(p('dashboard'))->assertOk()->assertInertia(fn ($page) => $page->component('home'));
});

it('opens the organization dashboard for the owner', function () {
    test()->actingAsMember('acme', owner: true);

    $this->get(p('resources/overview'))->assertOk()->assertInertia(fn ($page) => $page->component('organization/dashboard'));
});

it('sends the old organization dashboard address to its new one, branch and all', function () {
    test()->actingAsMember('acme', owner: true);

    $this->get(p('organization/dashboard'))->assertRedirect(p('resources/overview'));
    $this->get(p('organization/dashboard?branch=abc'))->assertRedirect(p('resources/overview').'?branch=abc');
});

it('sends someone without the organization straight to Management', function () {
    actingAsRole('assets_contributor');

    $this->get(p('resources/overview'))->assertRedirect(p('dashboard'));
});
