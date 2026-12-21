<?php

use App\Models\Grant;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\Workspace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| finance:demo-ecass (RFQ 5.5.11, 5.9.06, 5.15.08): loads demo books through the
| application's own services, so they balance; refuses to run twice.
*/

it('loads a balanced demo month for an NGO, once', function () {
    $this->actingAsMember('acme', ['finance.accounts.view']);
    $this->setUpFinance();
    $id = $this->asTenant('acme', fn () => Workspace::current()->organization_id);

    $code = Artisan::call('finance:demo-ecass', ['organization' => $id, '--month' => '2026-03', '--force' => true]);
    expect($code)->toBe(0, Artisan::output());

    $this->asTenant('acme', function () {
        expect(Grant::query()->count())->toBe(2)
            ->and(Journal::query()->where('source_type', 'finance.payroll.posted')->count())->toBe(1)
            ->and(DB::table('dimension_values')->where('kind', 'cost_centre')->count())->toBe(3)
            ->and(DB::table('withholding_rates')->where('name', 'like', '%set by E-CASS%')->count())->toBe(1)
            ->and((int) JournalLine::query()->sum('debit_minor'))->toBe((int) JournalLine::query()->sum('credit_minor'))
            ->and(JournalLine::query()->whereNotNull('grant_id')->count())->toBeGreaterThan(4);
    });

    expect(Artisan::call('finance:demo-ecass', ['organization' => $id, '--month' => '2026-03', '--force' => true]))->toBe(1);
});

it('refuses outside local without --force', function () {
    $this->actingAsMember('acme', ['finance.accounts.view']);
    $this->setUpFinance();
    $id = $this->asTenant('acme', fn () => Workspace::current()->organization_id);

    expect(Artisan::call('finance:demo-ecass', ['organization' => $id]))->toBe(1);
});
