<?php

use App\Finance\Currencies;
use App\Finance\DonorLayouts;
use App\Finance\Grants;
use App\Finance\Ledger;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\DonorLayout;
use App\Models\Grant;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

/*
| Donor-specific report layouts (RFQ 5.3.09): a donor's categories over a grant's
| spending, with budget, period, cumulative, variance and % spent; exported to
| Excel and PDF; the totals agree with the grant's donor report.
*/

function dlSetUp(): Grant
{
    test()->actingAsMember('acme', ['finance.reports.view', 'finance.grants.manage']);
    test()->setUpFinance();
    test()->travelTo('2026-06-30 10:00');

    return test()->asTenant('acme', function () {
        Workspace::current()->forceFill(['dimensions' => [DimensionValue::GRANT]])->save();
        $user = User::query()->firstOrFail();
        $donor = Donor::query()->create(['name' => 'EU']);
        $grant = app(Grants::class)->create($donor, 'EU-1', 'Health', 10_000_000, CarbonImmutable::parse('2026-01-01'), null, Grant::ON_SPENDING, $user);
        $tag = $grant->dimension;
        $account = fn (string $code) => Account::query()->where('code', $code)->firstOrFail();
        $ledger = app(Ledger::class);
        foreach ([['2026-02-10', '6100', 400_000], ['2026-06-05', '6100', 100_000], ['2026-06-06', '6000', 50_000], ['2026-06-07', '6900', 30_000]] as [$date, $code, $amount]) {
            $ledger->post(CarbonImmutable::parse($date), 'Spend', [
                ['account' => $account($code), 'debit' => $amount, 'grant' => $tag],
                ['account' => $account('2000'), 'credit' => $amount],
            ], [], $user);
        }

        return $grant;
    });
}

it('reports a grant by the donor\'s categories, with budget, period, cumulative, variance and % spent', function () {
    $grant = dlSetUp();
    $layout = $this->asTenant('acme', fn () => app(DonorLayouts::class)->fromTemplate($grant, 'eu', User::query()->firstOrFail()));
    $rows = $this->asTenant('acme', fn () => $layout->rows()->get());
    $payload = $rows->map(fn ($row) => ['category' => $row->category, 'account_ids' => $row->account_ids, 'budget' => $row->category === 'Human resources' ? '1000.00' : ''])->all();
    $this->put($this->workspaceUrl('acme', "grant-layouts/{$layout->id}"), ['name' => 'EU health', 'rows' => $payload])->assertSessionHasNoErrors();

    $report = $this->asTenant('acme', fn () => app(DonorLayouts::class)->report($layout->refresh(), CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30')));
    $hr = collect($report['rows'])->firstWhere('category', 'Human resources');
    $office = collect($report['rows'])->firstWhere('category', 'Local office');
    $other = collect($report['rows'])->firstWhere('category', 'Other costs, services');

    expect($hr['budgetMinor'])->toBe(100_000)
        ->and($hr['periodMinor'])->toBe(100_000)
        ->and($hr['toDateMinor'])->toBe(500_000)
        ->and($hr['varianceMinor'])->toBe(-400_000)
        ->and($hr['spent'])->toBe('500.0%')
        ->and($office['periodMinor'])->toBe(50_000)
        ->and($other['periodMinor'])->toBe(30_000)
        // The layout's total is the donor report's total.
        ->and($report['total']['toDateMinor'])->toBe(580_000)
        ->and($report['total']['periodMinor'])->toBe(180_000);
});

it('shows spending on an account no category names, so nothing drops out', function () {
    $grant = dlSetUp();
    $layout = $this->asTenant('acme', fn () => app(DonorLayouts::class)->create($grant, 'Only people', null, [['category' => 'People', 'account_ids' => [Account::query()->where('code', '6100')->value('id')], 'budget_minor' => 0]], User::query()->firstOrFail()));

    $report = $this->asTenant('acme', fn () => app(DonorLayouts::class)->report($layout, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-06-30')));

    expect(collect($report['rows'])->firstWhere('category', 'Not in any category')['toDateMinor'])->toBe(80_000)
        ->and($report['total']['toDateMinor'])->toBe(580_000);
});

it('exports a layout to Excel and PDF', function () {
    $grant = dlSetUp();
    $layout = $this->asTenant('acme', fn () => app(DonorLayouts::class)->fromTemplate($grant, 'usaid', User::query()->firstOrFail()));

    $xlsx = $this->get($this->workspaceUrl('acme', "grant-layouts/{$layout->id}?export=xlsx&from=2026-01-01&to=2026-06-30"));
    $pdf = $this->get($this->workspaceUrl('acme', "grant-layouts/{$layout->id}?export=pdf&from=2026-01-01&to=2026-06-30"));

    $xlsx->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('lets only grant managers build layouts, refuses an account in two categories, and audits changes', function () {
    $grant = dlSetUp();
    $this->post($this->workspaceUrl('acme', "grants/{$grant->id}/layouts"), ['template' => 'eu'])->assertSessionHasNoErrors();
    $layout = $this->asTenant('acme', fn () => DonorLayout::query()->sole());
    $six = $this->asTenant('acme', fn () => Account::query()->where('code', '6100')->value('id'));

    $this->put($this->workspaceUrl('acme', "grant-layouts/{$layout->id}"), ['name' => 'X', 'rows' => [['category' => 'A', 'account_ids' => [$six]], ['category' => 'B', 'account_ids' => [$six]]]])->assertSessionHasErrors('rows');
    $this->post($this->workspaceUrl('acme', "grants/{$grant->id}/layouts"), ['template' => 'nope'])->assertSessionHasErrors('template');

    $this->actingAsMember('acme', ['finance.reports.view'], user: $this->platformUser(['name' => 'Viewer']));
    $this->get($this->workspaceUrl('acme', "grant-layouts/{$layout->id}"))->assertOk();
    $this->put($this->workspaceUrl('acme', "grant-layouts/{$layout->id}"), ['name' => 'Y', 'rows' => [['category' => 'A']]])->assertForbidden();
    $this->post($this->workspaceUrl('acme', "grants/{$grant->id}/layouts"), ['template' => 'usaid'])->assertForbidden();

    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'donor_layout.created')->count()))->toBe(1);
});

it('reports a dollar grant in dollars and in the books\' currency', function () {
    $this->actingAsMember('acme', ['finance.reports.view', 'finance.grants.manage', 'finance.currencies.manage'], features: [Currencies::FEATURE]);
    $this->setUpFinance();
    $this->travelTo('2026-06-30 10:00');
    $this->asTenant('acme', fn () => Workspace::current()->forceFill(['dimensions' => [DimensionValue::GRANT]])->save());
    $donor = $this->asTenant('acme', fn () => Donor::query()->create(['name' => 'USAID']));
    $this->post($this->workspaceUrl('acme', 'currencies/rates'), ['currency' => 'USD', 'rate_on' => '2026-01-01', 'rate' => '1000'])->assertSessionHasNoErrors();
    $this->post($this->workspaceUrl('acme', 'grants'), ['donor_id' => $donor->id, 'code' => 'US-1', 'title' => 'WASH', 'agreement' => '10000', 'recognition' => 'on_spending', 'currency' => 'USD'])->assertSessionHasNoErrors();
    $layout = $this->asTenant('acme', function () {
        $user = User::query()->firstOrFail();
        $grant = Grant::query()->sole();
        app(Ledger::class)->post(CarbonImmutable::parse('2026-06-05'), 'Spend', [
            ['account' => Account::query()->where('code', '6100')->firstOrFail(), 'debit' => 100_000_00, 'grant' => $grant->dimension],
            ['account' => Account::query()->where('code', '2000')->firstOrFail(), 'credit' => 100_000_00],
        ], [], $user);

        return app(DonorLayouts::class)->create($grant, 'USAID', null, [['category' => 'Personnel', 'account_ids' => [Account::query()->where('code', '6100')->value('id')], 'budget_minor' => 5_000_00]], $user);
    });

    $report = $this->asTenant('acme', fn () => app(DonorLayouts::class)->report($layout, CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30')));
    $row = $report['rows'][0];

    expect($report['grantCurrency'])->toBe('USD')
        ->and($row['budgetMinor'])->toBe(5_000_00)
        ->and($row['toDateBooksMinor'])->toBe(100_000_00)
        ->and($row['toDateMinor'])->toBe(100_000_00 / 1000)
        ->and($row['budgetBooksMinor'])->toBe(5_000_00 * 1000);
});
