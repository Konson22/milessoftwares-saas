<?php

use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => petrolWorkspace());

it('shows the station report with grades, nozzles, attendants, payments and days', function () {
    $yard = forecourt();
    sell($yard, '10.000', '100.00');
    $today = now()->toDateString();

    $this->get(at("reports?from={$today}&to={$today}"))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('reports/index')
        ->has('presets', 5)
        ->where('period.sales.count', 1)
        ->has('period.days', 1)
        ->has('period.products', 1)
        ->has('period.nozzles', 1)
        ->has('period.attendants', 1)
        ->where('period.payments.0.totalMinor', 10000)
        ->has('previous.salesMinor'));
});

it('swaps a reversed range and caps the chart at 92 days', function () {
    forecourt();

    $this->get(at('reports?from=2026-12-31&to=2026-01-01'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('from', '2026-01-01')
        ->where('to', '2026-12-31')
        ->has('period.days', 92));
});
