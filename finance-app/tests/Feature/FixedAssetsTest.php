<?php

use App\Finance\FixedAssets;
use App\Models\Account;
use App\Models\AssetAdjustment;
use App\Models\AssetCategory;
use App\Models\AssetEvent;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\DepreciationRun;
use App\Models\DimensionValue;
use App\Models\FixedAsset;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\Supplier;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

const ASSET_KEEPER = [
    'finance.accounts.view', 'finance.accounts.manage', 'finance.journals.view', 'finance.journals.post',
    'finance.payables.view', 'finance.bills.manage', 'finance.reports.view', 'finance.assets.manage',
];

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->publishEventKeys();
    $this->setUpFinance('acme');
    // Below the limit, money leaving a bank posts directly: these books are set up with it.
    $this->paymentLimit('acme');
    $this->actingAsMember('acme', ASSET_KEEPER, features: [FixedAssets::FEATURE]);
});

function faUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function faAccount(string $code): Account
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole());
}

function faBalance(string $code): int
{
    return test()->asTenant('acme', fn () => (int) faAccount($code)->lines()->selectRaw('COALESCE(SUM(debit_minor - credit_minor), 0) AS balance')->value('balance'));
}

function faCategory(string $name, string $method, int $life, ?string $rate = null): AssetCategory
{
    test()->post(faUrl('asset-categories'), [
        'name' => $name, 'asset_account_id' => faAccount('1500')->id, 'accumulated_account_id' => faAccount('1590')->id,
        'expense_account_id' => faAccount('6400')->id, 'method' => $method, 'life_months' => $life, 'rate' => $rate,
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => AssetCategory::query()->where('name', $name)->sole());
}

/** A manual journal putting the amount in equipment, paid from the bank. */
function faPurchase(string $date, string $amount, string $memo): Journal
{
    test()->post(faUrl('journals'), ['entry_date' => $date, 'memo' => $memo, 'lines' => [
        ['account_id' => faAccount('1500')->id, 'debit' => $amount],
        ['account_id' => faAccount('1010')->id, 'credit' => $amount],
    ]])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Journal::query()->where('memo', $memo)->sole());
}

function faRegister(array $fields)
{
    return test()->post(faUrl('fixed-assets'), $fields + ['source' => 'journal']);
}

function faAsset(string $name): FixedAsset
{
    return test()->asTenant('acme', fn () => FixedAsset::query()->where('name', $name)->sole());
}

function faRun(string $month)
{
    return test()->post(faUrl('depreciation'), ['month' => $month]);
}

function faRegisterMatchesLedger(): void
{
    test()->get(faUrl('fixed-assets'))->assertInertia(fn (Assert $page) => $page->where('reconciliation', function ($rows) {
        foreach ($rows as $row) {
            expect($row['ledgerMinor'])->toBe($row['registerMinor'], $row['account']);
        }

        return count($rows) === 2;
    }));
}

it('is not found without the plan feature', function () {
    $this->actingAsMember('acme', ASSET_KEEPER);

    $this->get(faUrl('fixed-assets'))->assertNotFound();
    $this->get(faUrl('depreciation'))->assertNotFound();
    $this->post(faUrl('asset-categories'), ['name' => 'X'])->assertNotFound();
});

it('keeps the assets and their journals when the plan feature is withdrawn', function () {
    $tools = faCategory('Tools', AssetCategory::STRAIGHT_LINE, 10);
    $drill = faPurchase('2026-01-05', '100', 'Drill');
    faRegister(['asset_category_id' => $tools->id, 'name' => 'Drill', 'acquired_on' => '2026-01-05', 'cost' => '100', 'journal_id' => $drill->id])->assertRedirect();
    faRun('2026-01')->assertRedirect();
    $charged = faBalance('1590');

    // The next request after central withdraws it: no pages, no actions, no menu.
    $this->actingAsMember('acme', ASSET_KEEPER);
    $this->get(faUrl('fixed-assets'))->assertNotFound();
    faRun('2026-02')->assertNotFound();
    $this->get(faUrl('accounts'))->assertInertia(fn (Assert $page) => $page->where('fixedAssets', false));

    expect($charged)->toBeLessThan(0)
        ->and(faBalance('1590'))->toBe($charged)
        ->and($this->asTenant('acme', fn () => [FixedAsset::query()->count(), DepreciationRun::query()->count()]))->toBe([1, 1]);

    // Granted again, everything is where it was.
    $this->actingAsMember('acme', ASSET_KEEPER, features: [FixedAssets::FEATURE]);
    $this->get(faUrl('fixed-assets'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets', 1));
});

it('registers assets against the bill or journal that bought them, never more than it put in', function () {
    $vehicles = faCategory('Vehicles', AssetCategory::STRAIGHT_LINE, 36);
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Motors']));
    $this->post(faUrl('bills'), [
        'supplier_id' => $supplier->id, 'bill_date' => '2026-01-15',
        'lines' => [['account_id' => faAccount('1500')->id, 'description' => 'Pickup', 'amount' => '36000']],
    ])->assertSessionHasNoErrors();
    $bill = $this->asTenant('acme', fn () => Bill::query()->sole());

    $this->get(faUrl('fixed-assets'))->assertInertia(fn (Assert $page) => $page->has('sources.bills', 1));
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Pickup', 'acquired_on' => '2026-01-15', 'cost' => '36000', 'source' => 'bill', 'bill_id' => $bill->id])
        ->assertRedirect();
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Again', 'acquired_on' => '2026-01-15', 'cost' => '1', 'source' => 'bill', 'bill_id' => $bill->id])
        ->assertSessionHasErrors('bill_id');

    $pickup = faAsset('Pickup');
    expect($pickup->number)->toBe('FA-0001')
        ->and($pickup->life_months)->toBe(36)
        ->and($pickup->acquisition_journal_id)->toBe($bill->journal_id);

    $journal = faPurchase('2026-01-20', '500', 'Spare parts');
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Big', 'acquired_on' => '2026-01-20', 'cost' => '600', 'journal_id' => $journal->id])->assertSessionHasErrors('journal_id');
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Residual', 'acquired_on' => '2026-01-20', 'cost' => '500', 'residual' => '500', 'journal_id' => $journal->id])->assertSessionHasErrors('residual');
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Engine', 'acquired_on' => '2026-01-20', 'cost' => '500', 'journal_id' => $journal->id])->assertRedirect();

    faRegisterMatchesLedger();
});

it('runs depreciation month by month, once, never below the residual value', function () {
    $vehicles = faCategory('Vehicles', AssetCategory::STRAIGHT_LINE, 36);
    $tools = faCategory('Tools', AssetCategory::STRAIGHT_LINE, 3);
    $computers = faCategory('Computers', AssetCategory::DECLINING_BALANCE, 36, '40');
    $this->post(faUrl('asset-categories'), [
        'name' => 'Bad', 'asset_account_id' => faAccount('1500')->id, 'accumulated_account_id' => faAccount('1590')->id,
        'expense_account_id' => faAccount('6400')->id, 'method' => AssetCategory::DECLINING_BALANCE, 'life_months' => 12,
    ])->assertSessionHasErrors('rate');

    $truck = faPurchase('2026-01-15', '36000', 'Truck');
    $drill = faPurchase('2026-01-05', '100', 'Drill');
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Truck', 'acquired_on' => '2026-01-15', 'cost' => '36000', 'journal_id' => $truck->id])->assertRedirect();
    faRegister(['asset_category_id' => $tools->id, 'name' => 'Drill', 'acquired_on' => '2026-01-05', 'cost' => '100', 'residual' => '10', 'journal_id' => $drill->id])->assertRedirect();

    $this->get(faUrl('depreciation'))->assertInertia(fn (Assert $page) => $page
        ->where('next', '2026-01')
        ->where('runnable', true)
        ->where('preview.0.amountMinor', 100000)
        ->where('preview.1.amountMinor', 3000));

    faRun('2026-01')->assertSessionHasNoErrors();
    faRun('2026-01')->assertSessionHasErrors('month');
    faRun('2026-03')->assertSessionHasErrors('month'); // February first
    faRun('2099-01')->assertSessionHasErrors('month');
    faRun('2026-02')->assertSessionHasNoErrors();

    // Bought in February, registered after its run: March catches up.
    $laptop = faPurchase('2026-02-10', '1000', 'Laptop');
    faRegister(['asset_category_id' => $computers->id, 'name' => 'Laptop', 'acquired_on' => '2026-02-10', 'cost' => '1000', 'journal_id' => $laptop->id])->assertRedirect();
    faRun('2026-03')->assertSessionHasNoErrors();
    faRun('2026-04')->assertSessionHasNoErrors();
    faRun('2026-05')->assertSessionHasNoErrors();

    // 40% a year on the declining value: 3,333 then 3,222 (both in March), …
    expect($this->asTenant('acme', fn () => faAsset('Laptop')->depreciation()->join('depreciation_runs', 'depreciation_runs.id', '=', 'depreciation_lines.depreciation_run_id')->orderBy('depreciation_runs.month')->pluck('amount_minor')->all()))
        ->toBe([6555, 3115, 3011])
        // Three months of the drill's life, then nothing: it stops at its residual value.
        ->and($this->asTenant('acme', fn () => faAsset('Drill')->accumulated()))->toBe(9000)
        ->and($this->asTenant('acme', fn () => faAsset('Truck')->accumulated()))->toBe(500000)
        ->and(-faBalance('1590'))->toBe(500000 + 9000 + 6555 + 3115 + 3011)
        ->and(faBalance('6400'))->toBe(500000 + 9000 + 6555 + 3115 + 3011)
        ->and($this->asTenant('acme', fn () => DepreciationRun::query()->count()))->toBe(5);

    $this->get(faUrl('fixed-assets/'.faAsset('Drill')->id))->assertInertia(fn (Assert $page) => $page
        ->component('fixed-assets/show')
        ->has('schedule', 3)
        ->where('schedule.2.valueMinor', 1000)
        ->where('schedule.2.posted', true));

    faRegisterMatchesLedger();
});

it('undoes only the latest run, and reruns it the same', function () {
    $vehicles = faCategory('Vehicles', AssetCategory::STRAIGHT_LINE, 36);
    $truck = faPurchase('2026-01-15', '36000', 'Truck');
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Truck', 'acquired_on' => '2026-01-15', 'cost' => '36000', 'journal_id' => $truck->id])->assertRedirect();
    faRun('2026-01')->assertSessionHasNoErrors();
    faRun('2026-02')->assertSessionHasNoErrors();
    [$january, $february] = $this->asTenant('acme', fn () => DepreciationRun::query()->orderBy('month')->get()->all());

    $this->delete(faUrl("depreciation/{$january->id}"))->assertSessionHasErrors('run');
    $this->delete(faUrl("depreciation/{$february->id}"))->assertSessionHasNoErrors();
    expect(-faBalance('1590'))->toBe(100000)
        ->and($this->asTenant('acme', fn () => Journal::query()->where('source_type', Journal::REVERSAL)->count()))->toBe(1);

    faRun('2026-02')->assertSessionHasNoErrors();
    expect(-faBalance('1590'))->toBe(200000);
    faRegisterMatchesLedger();
});

it('disposes of an asset with the gain or loss, and stops depreciating it', function () {
    $vehicles = faCategory('Vehicles', AssetCategory::STRAIGHT_LINE, 36);
    $truck = faPurchase('2026-01-15', '36000', 'Truck');
    $van = faPurchase('2026-01-15', '1200', 'Van');
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Truck', 'acquired_on' => '2026-01-15', 'cost' => '36000', 'journal_id' => $truck->id])->assertRedirect();
    faRegister(['asset_category_id' => $vehicles->id, 'name' => 'Van', 'acquired_on' => '2026-01-15', 'cost' => '1200', 'journal_id' => $van->id])->assertRedirect();
    foreach (['2026-01', '2026-02', '2026-03', '2026-04'] as $month) {
        faRun($month)->assertSessionHasNoErrors();
    }
    $truck = faAsset('Truck');
    $april = $this->asTenant('acme', fn () => DepreciationRun::query()->orderByDesc('month')->first());

    $dispose = fn (FixedAsset $asset, array $fields) => $this->post(faUrl("fixed-assets/{$asset->id}/dispose"), $fields);
    $dispose($truck, ['disposed_on' => '2026-03-15', 'proceeds' => '33000', 'account_id' => faAccount('1010')->id])->assertSessionHasErrors('disposed_on');
    $dispose($truck, ['disposed_on' => '2026-04-20', 'proceeds' => '33000'])->assertSessionHasErrors('account_id');

    // Value 36,000 − 4,000 = 32,000; sold for 33,000: a gain of 1,000.
    $bank = faBalance('1010');
    $dispose($truck, ['disposed_on' => '2026-04-20', 'proceeds' => '33000', 'account_id' => faAccount('1010')->id])->assertSessionHasNoErrors();
    expect(faBalance('6960'))->toBe(-100000)
        ->and(faBalance('1010') - $bank)->toBe(3300000)
        ->and(faBalance('1500'))->toBe(120000)
        ->and($this->asTenant('acme', fn () => $truck->refresh()->disposed()))->toBeTrue();
    $dispose($truck, ['disposed_on' => '2026-04-21'])->assertSessionHasErrors('disposed_on');
    $this->delete(faUrl("depreciation/{$april->id}"))->assertSessionHasErrors('run');

    // Written off with nothing received: the remaining value is a loss.
    faRun('2026-05')->assertSessionHasNoErrors();
    $this->get(faUrl('depreciation'))->assertInertia(fn (Assert $page) => $page->where('runs.0.assets', 1));
    $dispose(faAsset('Van'), ['disposed_on' => '2026-05-31'])->assertSessionHasNoErrors();
    expect(faBalance('6960'))->toBe(-100000 + (120000 - 16667)) // five months: 1,200 × 5 / 36
        ->and(faBalance('1500'))->toBe(0)
        ->and(faBalance('1590'))->toBe(0);

    faRegisterMatchesLedger();
});

it('keeps registering, running and disposing to those who manage assets', function () {
    $this->actingAsMember('acme', ['finance.accounts.view'], features: [FixedAssets::FEATURE]);

    $this->get(faUrl('fixed-assets'))->assertOk();
    $this->get(faUrl('asset-categories'))->assertOk();
    $this->get(faUrl('depreciation'))->assertInertia(fn (Assert $page) => $page->component('depreciation/index')->where('next', null));
    $this->post(faUrl('asset-categories'), ['name' => 'X'])->assertForbidden();
    $this->post(faUrl('fixed-assets'), ['name' => 'X'])->assertForbidden();
    $this->post(faUrl('depreciation'), ['month' => '2026-01'])->assertForbidden();
});

/*
| Phase 9: impairment and revaluation (IAS 36 / IAS 16) re-basing later
| depreciation, the revaluation surplus realised on disposal, and transfers
| charging depreciation to the asset's cost centre, project and grant.
*/

function faBought(string $name, string $cost, int $life, string $acquiredOn): string
{
    $category = faCategory("{$name} kind", AssetCategory::STRAIGHT_LINE, $life);
    $journal = faPurchase($acquiredOn, $cost, "Bought {$name}");
    faRegister(['asset_category_id' => $category->id, 'name' => $name, 'acquired_on' => $acquiredOn, 'cost' => $cost, 'journal_id' => $journal->id])->assertSessionHasNoErrors();

    return faAsset($name)->id;
}

function faRevalue(string $id, string $kind, string $on, string $value)
{
    return test()->post(faUrl("fixed-assets/{$id}/revalue"), ['kind' => $kind, 'adjusted_on' => $on, 'value' => $value, 'reason' => 'Valuer report']);
}

it('impairs an asset and depreciates what is left over the rest of its life', function () {
    $id = faBought('Generator', '1000', 10, '2026-01-10');
    foreach (['2026-01', '2026-02', '2026-03'] as $month) {
        faRun($month)->assertSessionHasNoErrors();
    }

    faRevalue($id, AssetAdjustment::IMPAIRMENT, '2026-02-28', '350')->assertSessionHasErrors('adjusted_on'); // March is run
    faRevalue($id, AssetAdjustment::IMPAIRMENT, '2026-03-31', '800')->assertSessionHasErrors('value'); // above value, nothing to reverse
    faRevalue($id, AssetAdjustment::IMPAIRMENT, '2026-03-31', '350')->assertSessionHasNoErrors();

    expect(faBalance('6970'))->toBe(350_00)->and(faBalance('1590'))->toBe(-650_00);
    $this->delete(faUrl('depreciation/'.$this->asTenant('acme', fn () => DepreciationRun::query()->whereDate('month', '2026-03-01')->sole()->id)))
        ->assertSessionHasErrors('run');

    // 350 over the 7 months left.
    faRun('2026-04')->assertSessionHasNoErrors();
    $this->get(faUrl("fixed-assets/{$id}"))->assertInertia(fn (Assert $page) => $page
        ->where('asset.valueMinor', 300_00)
        ->where('asset.impairedMinor', 350_00)
        ->where('schedule.3.amountMinor', 50_00)
        ->where('schedule.9.valueMinor', 0)
        ->where('adjustments.0.lossMinor', 350_00));

    // Written back up, at most to what was impaired.
    faRevalue($id, AssetAdjustment::IMPAIRMENT, '2026-04-30', '700')->assertSessionHasErrors('value');
    faRevalue($id, AssetAdjustment::IMPAIRMENT, '2026-04-30', '500')->assertSessionHasNoErrors();
    expect(faBalance('6970'))->toBe(150_00);
    faRegisterMatchesLedger();
});

it('revalues through the surplus, takes decreases from it first, and realises it on disposal', function () {
    $id = faBought('Building', '1200', 12, '2026-01-05');
    faRun('2026-01')->assertSessionHasNoErrors();

    faRevalue($id, AssetAdjustment::REVALUATION, '2026-01-31', '1430')->assertSessionHasNoErrors(); // +330 surplus
    expect(faBalance('3200'))->toBe(-330_00)->and(faBalance('1500'))->toBe(1530_00);

    faRun('2026-02')->assertSessionHasNoErrors(); // 1430 over 11 months
    faRevalue($id, AssetAdjustment::REVALUATION, '2026-02-28', '900')->assertSessionHasNoErrors(); // -400: 330 surplus, 70 loss
    expect(faBalance('3200'))->toBe(0)->and(faBalance('6970'))->toBe(70_00);

    faRun('2026-03')->assertSessionHasNoErrors(); // 900 over 10 months
    faRevalue($id, AssetAdjustment::REVALUATION, '2026-03-31', '1000')->assertSessionHasNoErrors(); // +190: 70 reverses the loss, 120 surplus
    expect(faBalance('6970'))->toBe(0)->and(faBalance('3200'))->toBe(-120_00);
    faRegisterMatchesLedger();

    $this->post(faUrl("fixed-assets/{$id}/dispose"), ['disposed_on' => '2026-03-31', 'proceeds' => '1000', 'account_id' => faAccount('1010')->id])
        ->assertSessionHasNoErrors();
    expect(faBalance('1500'))->toBe(0)->and(faBalance('1590'))->toBe(0)->and(faBalance('3200'))->toBe(0)
        ->and(faBalance('6960'))->toBe(0)->and(faBalance('3100'))->toBe(-120_00);
    expect($this->asTenant('acme', fn () => Journal::query()->where('source_type', Journal::ASSET_VALUATION)->count()))->toBe(3);
});

it('moves an asset and charges its depreciation to its cost centre, project and grant', function () {
    [$centre, $project, $grant, $otherKind] = $this->asTenant('acme', function () {
        Workspace::query()->firstOrFail()->forceFill(['dimensions' => [DimensionValue::GRANT]])->save();

        return [
            DimensionValue::query()->create(['kind' => DimensionValue::COST_CENTRE, 'code' => 'CC1', 'name' => 'Field office', 'active' => true]),
            DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'P1', 'name' => 'Clinic', 'active' => true]),
            DimensionValue::query()->create(['kind' => DimensionValue::GRANT, 'code' => 'G1', 'name' => 'Health fund', 'active' => true]),
            DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'P2', 'name' => 'School', 'active' => true]),
        ];
    });
    $id = faBought('Vehicle', '1200', 12, '2026-01-05');
    $move = fn (array $fields) => $this->post(faUrl("fixed-assets/{$id}/transfer"), $fields + ['transferred_on' => '2026-01-20', 'reason' => 'Posted to the field']);

    $move(['cost_centre_id' => $otherKind->id])->assertSessionHasErrors('cost_centre_id');
    $move([])->assertSessionHasErrors('reason'); // nothing changed
    $move(['tag' => 'MGL-V-01', 'serial_number' => 'VIN-123', 'location' => 'Juba', 'custodian' => 'Driver', 'cost_centre_id' => $centre->id, 'project_id' => $project->id, 'grant_id' => $grant->id])
        ->assertSessionHasNoErrors();

    faRun('2026-01')->assertSessionHasNoErrors();
    $line = $this->asTenant('acme', fn () => JournalLine::query()->where('account_id', faAccount('6400')->id)->sole());
    expect($line->cost_centre_id)->toBe($centre->id)->and($line->project_id)->toBe($project->id)->and($line->grant_id)->toBe($grant->id);

    $this->get(faUrl("fixed-assets/{$id}"))->assertInertia(fn (Assert $page) => $page
        ->where('asset.assignment.location', 'Juba')->where('asset.assignment.serial_number', 'VIN-123')
        ->where('adjustments.0.kind', AssetAdjustment::TRANSFER)
        ->where('adjustments.0.after.grant_id', $grant->label())
        ->where('adjustments.0.before.location', null));

    // Only asset managers adjust.
    $this->actingAsMember('acme', ['finance.accounts.view'], features: [FixedAssets::FEATURE], user: $this->platformUser(['name' => 'Viewer', 'email' => 'viewer@acme.test']));
    $move(['location' => 'Wau'])->assertForbidden();
    faRevalue($id, AssetAdjustment::IMPAIRMENT, '2026-01-31', '1')->assertForbidden();
    expect($this->asTenant('acme', fn () => Account::query()->where('code', '6970')->exists()))->toBeFalse();
});

it('keeps a log of maintenance and physical verification, only ever added to, audited and for asset managers', function () {
    $tools = faCategory('Tools', 'straight_line', 60);
    $drill = faPurchase('2026-01-05', '100.00', 'Drill');
    faRegister(['asset_category_id' => $tools->id, 'name' => 'Generator', 'acquired_on' => '2026-01-05', 'cost' => '100', 'journal_id' => $drill->id])->assertRedirect();
    $id = faAsset('Generator')->id;
    $ledger = faBalance('1500');

    $this->post(faUrl("fixed-assets/{$id}/log"), ['kind' => 'maintenance', 'event_on' => '2026-02-01', 'summary' => 'Oil change', 'by_whom' => 'Juba Motors', 'cost' => '35.50', 'next_due_on' => '2026-08-01'])
        ->assertSessionHasNoErrors();
    $this->post(faUrl("fixed-assets/{$id}/log"), ['kind' => 'verification', 'event_on' => '2026-03-01', 'summary' => 'Annual count', 'outcome' => 'moved', 'found_location' => 'Wau field office'])
        ->assertSessionHasNoErrors();

    $events = $this->asTenant('acme', fn () => AssetEvent::query()->where('fixed_asset_id', $id)->orderBy('event_on')->get());
    expect($events)->toHaveCount(2)
        ->and($events[0]->cost_minor)->toBe(3550)
        ->and($events[0]->next_due_on->toDateString())->toBe('2026-08-01')
        ->and($events[1]->outcome)->toBe('moved')
        ->and($events[1]->cost_minor)->toBeNull()
        ->and(faBalance('1500'))->toBe($ledger);
    $this->asTenant('acme', fn () => expect(AuditEvent::query()->whereIn('action', ['fixed_asset.maintenance_logged', 'fixed_asset.verification_logged'])->count())->toBe(2));
    $this->get(faUrl("fixed-assets/{$id}"))->assertInertia(fn (Assert $page) => $page->has('events', 2)->where('events.0.kind', 'verification'));

    // A verification must say what it found; the next service must be after this one.
    $this->post(faUrl("fixed-assets/{$id}/log"), ['kind' => 'verification', 'event_on' => '2026-03-02', 'summary' => 'Count'])->assertSessionHasErrors('outcome');
    $this->post(faUrl("fixed-assets/{$id}/log"), ['kind' => 'maintenance', 'event_on' => '2026-03-02', 'summary' => 'Service', 'next_due_on' => '2026-03-01'])->assertSessionHasErrors('next_due_on');

    // Nothing edits or removes an entry.
    expect(collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'fixed-assets/{asset}/log') && $route->methods()[0] !== 'POST'))->toHaveCount(0);

    // Not for a disposed asset, and not without permission.
    $this->post(faUrl("fixed-assets/{$id}/dispose"), ['disposed_on' => '2026-04-01', 'proceeds' => '0', 'account_id' => faAccount('1010')->id])->assertSessionHasNoErrors();
    $this->post(faUrl("fixed-assets/{$id}/log"), ['kind' => 'maintenance', 'event_on' => '2026-04-02', 'summary' => 'Late'])->assertSessionHasErrors('summary');

    $this->actingAsMember('acme', ['finance.accounts.view'], features: [FixedAssets::FEATURE], user: $this->platformUser(['name' => 'Viewer']));
    $this->post(faUrl("fixed-assets/{$id}/log"), ['kind' => 'maintenance', 'event_on' => '2026-03-03', 'summary' => 'Nope'])->assertForbidden();
});

it('lists services due and assets that need verifying', function () {
    $this->travelTo('2026-10-20 09:00');
    $tools = faCategory('Tools', 'straight_line', 60);
    $journal = faPurchase('2026-01-05', '300.00', 'Equipment');
    foreach (['Generator', 'Drill', 'Saw'] as $name) {
        faRegister(['asset_category_id' => $tools->id, 'name' => $name, 'acquired_on' => '2026-01-05', 'cost' => '100', 'journal_id' => $journal->id])->assertRedirect();
    }
    $log = fn (string $name, array $entry) => $this->post(faUrl('fixed-assets/'.faAsset($name)->id.'/log'), $entry)->assertSessionHasNoErrors();
    $log('Generator', ['kind' => 'maintenance', 'event_on' => '2026-04-01', 'summary' => 'Oil change', 'next_due_on' => '2026-10-10']);
    $log('Generator', ['kind' => 'verification', 'event_on' => '2026-09-01', 'summary' => 'Count', 'outcome' => 'found']);
    $log('Drill', ['kind' => 'verification', 'event_on' => '2025-01-01', 'summary' => 'Count', 'outcome' => 'found']);
    $log('Saw', ['kind' => 'verification', 'event_on' => '2026-09-01', 'summary' => 'Count', 'outcome' => 'missing']);

    $this->get(faUrl('fixed-assets/follow-up'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('fixed-assets/follow-up')
        ->has('service', 1)->where('service.0.name', 'Generator')->where('service.0.daysOverdue', 10)
        ->has('verification', 2)->where('verification.0.name', 'Drill')->where('verification.1.reason', 'Last found missing'));

    // A newer service with a later due date clears it; a short window flags more.
    $log('Generator', ['kind' => 'maintenance', 'event_on' => '2026-10-15', 'summary' => 'Serviced', 'next_due_on' => '2027-04-15']);
    $this->get(faUrl('fixed-assets/follow-up?months=1'))->assertInertia(fn (Assert $page) => $page->has('service', 0)->has('verification', 3));
});
