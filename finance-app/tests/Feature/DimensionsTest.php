<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\DimensionValue;
use App\Models\Journal;
use App\Models\JournalLine;
use App\Models\Supplier;
use Inertia\Testing\AssertableInertia as Assert;

const DIMENSION_KEEPER = [
    'finance.accounts.view', 'finance.accounts.manage', 'finance.journals.view', 'finance.journals.post', 'finance.journals.reverse',
    'finance.payables.view', 'finance.bills.manage', 'finance.reports.view',
];

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->publishEventKeys();
    $this->setUpFinance('acme');
    // Below the limit, money leaving a bank posts directly: these books are set up with it.
    $this->paymentLimit('acme');
    $this->actingAsMember('acme', DIMENSION_KEEPER);
});

function dimUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function dimAccount(string $code): Account
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole());
}

function dimValue(string $kind, string $code, string $name = 'Value'): DimensionValue
{
    test()->post(dimUrl('dimensions'), ['kind' => $kind, 'code' => $code, 'name' => $name])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => DimensionValue::query()->where('kind', $kind)->where('code', strtoupper($code))->sole());
}

/**
 * @param  array{cost_centre_id?: string, project_id?: string}  $dimensions  on the first (debit) line
 */
function dimEntry(string $date, string $debit, string $credit, string $amount, array $dimensions = [], string $memo = 'Entry')
{
    return test()->post(dimUrl('journals'), [
        'entry_date' => $date,
        'memo' => $memo,
        'lines' => [
            ['account_id' => dimAccount($debit)->id, 'debit' => $amount] + $dimensions,
            ['account_id' => dimAccount($credit)->id, 'credit' => $amount],
        ],
    ]);
}

function requireOn(string $code, bool $costCentre, bool $project = false): void
{
    $account = dimAccount($code);
    test()->put(dimUrl("accounts/{$account->id}"), [
        'code' => $account->code, 'name' => $account->name, 'type' => $account->type->value, 'active' => '1',
        'requires_cost_centre' => $costCentre ? '1' : '0', 'requires_project' => $project ? '1' : '0',
    ])->assertSessionHasNoErrors();
}

it('keeps codes unique per kind and closes values instead of deleting them', function () {
    $admin = dimValue(DimensionValue::COST_CENTRE, 'adm', 'Administration');
    expect($admin->code)->toBe('ADM')->and($admin->label())->toBe('ADM · Administration');

    $this->post(dimUrl('dimensions'), ['kind' => 'cost_centre', 'code' => 'ADM', 'name' => 'Again'])->assertSessionHasErrors('code');
    dimValue(DimensionValue::PROJECT, 'ADM', 'A project may share the code');

    $this->put(dimUrl("dimensions/{$admin->id}"), ['code' => 'ADM', 'name' => 'Admin', 'active' => '0'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $admin->refresh()->active))->toBeFalse();

    // A closed value is not offered, and not accepted, on new lines.
    dimEntry('2026-10-01', '6000', '1010', '10', ['cost_centre_id' => $admin->id])->assertSessionHasErrors('lines.0.cost_centre_id');
    $this->get(dimUrl('journals/create'))->assertInertia(fn (Assert $page) => $page->where('dimensions.0.kind', 'cost_centre')->where('dimensions.0.options', []));
});

it('requires the dimensions an account asks for on entries made by hand, and keeps them on reversal', function () {
    $clinic = dimValue(DimensionValue::COST_CENTRE, 'CLN', 'Clinic');
    $grant = dimValue(DimensionValue::PROJECT, 'GR1', 'Grant 1');
    requireOn('6000', costCentre: true, project: true);

    dimEntry('2026-10-01', '6000', '1010', '100')->assertSessionHasErrors(['lines.0' => '6000 Rent needs a cost centre.']);
    dimEntry('2026-10-01', '6000', '1010', '100', ['cost_centre_id' => $clinic->id])->assertSessionHasErrors(['lines.0' => '6000 Rent needs a project.']);
    dimEntry('2026-10-01', '6000', '1010', '100', ['cost_centre_id' => $grant->id, 'project_id' => $grant->id])->assertSessionHasErrors('lines.0.cost_centre_id');
    dimEntry('2026-10-01', '6000', '1010', '100', ['cost_centre_id' => $clinic->id, 'project_id' => $grant->id], 'Rent')->assertSessionHasNoErrors();

    $journal = $this->asTenant('acme', fn () => Journal::query()->where('memo', 'Rent')->sole());
    $this->get(dimUrl("journals/{$journal->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('journal.lines.0.dimensions', ['CLN · Clinic', 'GR1 · Grant 1'])
        ->where('journal.lines.1.dimensions', []));

    // The reversal takes the same line off the same cost centre and project.
    $this->post(dimUrl("journals/{$journal->id}/reverse"), ['entry_date' => '2026-10-02', 'reason' => 'Wrong month'])->assertSessionHasNoErrors();
    $this->asTenant('acme', function () use ($clinic, $grant) {
        $reversed = JournalLine::query()->where('account_id', Account::query()->where('code', '6000')->sole()->id)->where('credit_minor', 10000)->sole();
        expect($reversed->cost_centre_id)->toBe($clinic->id)->and($reversed->project_id)->toBe($grant->id);
    });
});

it('requires them on bills too, but never refuses a product event', function () {
    $clinic = dimValue(DimensionValue::COST_CENTRE, 'CLN', 'Clinic');
    requireOn('6200', costCentre: true);
    requireOn('4000', costCentre: true);
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Power company']));
    $bill = fn (array $dimensions) => $this->post(dimUrl('bills'), [
        'supplier_id' => $supplier->id, 'bill_date' => '2026-10-01',
        'lines' => [['account_id' => dimAccount('6200')->id, 'description' => 'Electricity', 'amount' => '120'] + $dimensions],
    ]);

    $bill([])->assertSessionHasErrors('lines.0');
    $bill(['cost_centre_id' => $clinic->id])->assertSessionHasNoErrors();

    // A sale from a product posts to sales revenue with no cost centre.
    $this->sendEvent('finance.invoice.issued', 'sale:S-1:invoice', [
        'invoice_number' => 'S-1', 'branch_id' => null, 'customer_reference' => null, 'currency' => 'SSP',
        'total_minor' => 5000, 'tax_minor' => 0, 'due_on' => null,
        'lines' => [['description' => 'Goods', 'quantity' => 1, 'amount_minor' => 5000, 'revenue_account' => null]],
    ], occurredAt: '2026-10-02T09:00:00+00:00')->assertCreated();
    expect($this->asTenant('acme', fn () => Journal::query()->where('source_reference', 'S-1')->exists()))->toBeTrue();
});

it('splits profit and loss by cost centre into columns that add up to the whole', function () {
    $clinic = dimValue(DimensionValue::COST_CENTRE, 'CLN', 'Clinic');
    $admin = dimValue(DimensionValue::COST_CENTRE, 'ADM', 'Administration');
    dimEntry('2026-10-01', '1010', '4900', '1000', memo: 'Income, no cost centre');
    dimEntry('2026-10-02', '6000', '1010', '300', ['cost_centre_id' => $clinic->id]);
    dimEntry('2026-10-03', '6000', '1010', '200', ['cost_centre_id' => $admin->id]);
    dimEntry('2026-10-04', '6200', '1010', '50', ['cost_centre_id' => $clinic->id]);
    dimEntry('2026-10-05', '6900', '1010', '25');

    $this->get(dimUrl('reports/profit-and-loss-by-dimension?from=2026-10-01&to=2026-10-31&by=cost_centre'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/profit-and-loss-by-dimension')
            ->where('columns', [
                ['id' => $admin->id, 'label' => 'ADM · Administration'],
                ['id' => $clinic->id, 'label' => 'CLN · Clinic'],
                ['id' => 'none', 'label' => 'No cost centre'],
            ])
            ->where("profit.{$clinic->id}", -35000)
            ->where("profit.{$admin->id}", -20000)
            ->where('profit.none', 100000 - 2500)
            ->where("expenseTotals.{$clinic->id}", 35000)
            ->where('profitMinor', 100000 - 57500));

    // Each column is the profit and loss filtered to it.
    $this->get(dimUrl("reports/profit-and-loss?from=2026-10-01&to=2026-10-31&cost_centre={$clinic->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('profitMinor', -35000)->where('dimensionFilter.cost_centre', $clinic->id)->has('expenses', 2));
    $this->get(dimUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&cost_centre=none'))
        ->assertInertia(fn (Assert $page) => $page->where('profitMinor', 97500)->where('revenueMinor', 100000));
    $this->get(dimUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&cost_centre=01a1a1a1-0000-7000-8000-000000000001'))
        ->assertSessionHasErrors('cost_centre');
    $this->get(dimUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&project=clinic'))
        ->assertSessionHasErrors('project');

    // The trial balance filters the same way (and need not balance).
    $this->get(dimUrl("reports/trial-balance?as_of=2026-10-31&cost_centre={$clinic->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('debitMinor', 35000)->where('creditMinor', 0));

    $csv = xlsxText($this->get(dimUrl('reports/profit-and-loss-by-dimension?from=2026-10-01&to=2026-10-31&by=cost_centre&export=statement'))->assertOk()->streamedContent());
    expect($csv)->toContain('Section,Code,Account,"ADM · Administration","CLN · Clinic","No cost centre",Total')
        ->toContain('Expenses,6000,Rent,200,300,0,500');
});

it('keeps managing cost centres and projects to those who manage accounts', function () {
    $this->actingAsMember('acme', ['finance.accounts.view']);
    $this->get(dimUrl('dimensions'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('dimensions/index'));
    $this->post(dimUrl('dimensions'), ['kind' => 'project', 'code' => 'X', 'name' => 'X'])->assertForbidden();
});

function enableDimensions(array $kinds): void
{
    test()->put(dimUrl('dimensions-settings'), ['dimensions' => $kinds])->assertSessionHasNoErrors();
}

function requireKinds(string $code, array $kinds): void
{
    $account = dimAccount($code);
    test()->put(dimUrl("accounts/{$account->id}"), [
        'code' => $account->code, 'name' => $account->name, 'type' => $account->type->value, 'active' => '1',
    ] + array_fill_keys(array_map(fn (string $kind) => "requires_{$kind}", $kinds), '1'))->assertSessionHasNoErrors();
}

it('offers activities, funds and grants only once the organization switches them on, and audits the switch', function () {
    // Off: not offered, not accepted, and a grant id sent anyway is not read.
    $this->get(dimUrl('journals/create'))->assertInertia(fn (Assert $page) => $page->count('dimensions', 2));
    $this->post(dimUrl('dimensions'), ['kind' => 'grant', 'code' => 'G1', 'name' => 'Grant'])->assertSessionHasErrors('kind');

    enableDimensions(['grant', 'fund']);
    $grant = dimValue(DimensionValue::GRANT, 'G1', 'Health grant');
    $this->get(dimUrl('journals/create'))->assertInertia(fn (Assert $page) => $page
        ->count('dimensions', 4)
        ->where('dimensions.2.kind', 'fund')
        ->where('dimensions.3.kind', 'grant')
        ->where('dimensions.3.options.0.label', 'G1 · Health grant'));

    dimEntry('2026-10-01', '6000', '1010', '40', ['grant_id' => $grant->id], 'Grant rent')->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => expect(JournalLine::query()->where('debit_minor', 4000)->sole()->grant_id)->toBe($grant->id));

    // Switching it off keeps the lines; the id is then simply not read.
    enableDimensions([]);
    dimEntry('2026-10-02', '6000', '1010', '10', ['grant_id' => $grant->id], 'Ignored grant')->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => expect(JournalLine::query()->where('debit_minor', 1000)->sole()->grant_id)->toBeNull());
    $this->asTenant('acme', fn () => expect(JournalLine::query()->where('debit_minor', 4000)->sole()->grant_id)->toBe($grant->id));

    $this->asTenant('acme', fn () => expect(AuditEvent::query()->where('action', 'dimensions.settings_changed')->orderBy('created_at')->orderBy('id')->get()->map->after->all())
        ->toBe([['dimensions' => ['fund', 'grant']], ['dimensions' => []]]));

    $this->actingAsMember('acme', ['finance.accounts.view']);
    $this->put(dimUrl('dimensions-settings'), ['dimensions' => ['grant']])->assertForbidden();
});

it('requires a grant where the account says so, keeps it on bills and reversals, and only while grants are on', function () {
    enableDimensions(['grant']);
    $grant = dimValue(DimensionValue::GRANT, 'G1', 'Health grant');
    requireKinds('6200', ['grant']);

    dimEntry('2026-10-01', '6200', '1010', '10')->assertSessionHasErrors(['lines.0' => '6200 Utilities needs a grant.']);
    // A project is not a grant.
    $project = dimValue(DimensionValue::PROJECT, 'P1', 'Project');
    dimEntry('2026-10-01', '6200', '1010', '10', ['grant_id' => $project->id])->assertSessionHasErrors('lines.0.grant_id');

    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Power company']));
    $this->post(dimUrl('bills'), [
        'supplier_id' => $supplier->id, 'bill_date' => '2026-10-01',
        'lines' => [['account_id' => dimAccount('6200')->id, 'description' => 'Electricity', 'amount' => '120', 'grant_id' => $grant->id]],
    ])->assertSessionHasNoErrors();
    $line = $this->asTenant('acme', fn () => JournalLine::query()->where('debit_minor', 12000)->sole());
    expect($line->grant_id)->toBe($grant->id);

    dimEntry('2026-10-03', '6200', '1010', '30', ['grant_id' => $grant->id], 'Grant utilities')->assertSessionHasNoErrors();
    $journal = $this->asTenant('acme', fn () => Journal::query()->where('memo', 'Grant utilities')->sole());
    $this->post(dimUrl("journals/{$journal->id}/reverse"), ['entry_date' => '2026-10-04', 'reason' => 'Wrong grant'])->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => expect(JournalLine::query()->where('credit_minor', 3000)->where('account_id', dimAccount('6200')->id)->sole()->grant_id)->toBe($grant->id));

    // Grants switched off: the account's requirement no longer applies.
    enableDimensions([]);
    dimEntry('2026-10-05', '6200', '1010', '10')->assertSessionHasNoErrors();
});

it('refuses a value outside its dates on entries made by hand', function () {
    enableDimensions(['activity']);
    $this->post(dimUrl('dimensions'), ['kind' => 'activity', 'code' => 'TR', 'name' => 'Training', 'starts_on' => '2026-10-10', 'ends_on' => '2026-10-20'])->assertSessionHasNoErrors();
    $this->post(dimUrl('dimensions'), ['kind' => 'activity', 'code' => 'BAD', 'name' => 'Bad', 'starts_on' => '2026-10-10', 'ends_on' => '2026-10-01'])->assertSessionHasErrors('ends_on');
    $training = $this->asTenant('acme', fn () => DimensionValue::query()->where('code', 'TR')->sole());

    dimEntry('2026-10-09', '6000', '1010', '10', ['activity_id' => $training->id])->assertSessionHasErrors(['lines.0' => 'TR · Training is not open for entries on 9 Oct 2026.']);
    dimEntry('2026-10-21', '6000', '1010', '10', ['activity_id' => $training->id])->assertSessionHasErrors('lines.0');
    dimEntry('2026-10-10', '6000', '1010', '10', ['activity_id' => $training->id])->assertSessionHasNoErrors();
    dimEntry('2026-10-20', '6000', '1010', '10', ['activity_id' => $training->id])->assertSessionHasNoErrors();
});

it('rolls a value up into its parent in reports, and refuses a parent loop', function () {
    $health = dimValue(DimensionValue::COST_CENTRE, 'HLT', 'Health');
    $this->post(dimUrl('dimensions'), ['kind' => 'cost_centre', 'code' => 'CLN', 'name' => 'Clinic', 'parent_id' => $health->id])->assertSessionHasNoErrors();
    $clinic = $this->asTenant('acme', fn () => DimensionValue::query()->where('code', 'CLN')->sole());
    $this->post(dimUrl('dimensions'), ['kind' => 'cost_centre', 'code' => 'LAB', 'name' => 'Lab', 'parent_id' => $clinic->id])->assertSessionHasNoErrors();
    $lab = $this->asTenant('acme', fn () => DimensionValue::query()->where('code', 'LAB')->sole());
    $other = dimValue(DimensionValue::COST_CENTRE, 'ADM', 'Administration');

    dimEntry('2026-10-01', '6000', '1010', '100', ['cost_centre_id' => $health->id]);
    dimEntry('2026-10-02', '6000', '1010', '20', ['cost_centre_id' => $clinic->id]);
    dimEntry('2026-10-03', '6000', '1010', '3', ['cost_centre_id' => $lab->id]);
    dimEntry('2026-10-04', '6000', '1010', '1000', ['cost_centre_id' => $other->id]);

    $profit = fn (string $id) => $this->get(dimUrl("reports/profit-and-loss?from=2026-10-01&to=2026-10-31&cost_centre={$id}"))->assertOk()->viewData('page')['props']['profitMinor'];
    expect($profit($health->id))->toBe(-12300)
        ->and($profit($clinic->id))->toBe(-2300)
        ->and($profit($lab->id))->toBe(-300);

    // Health cannot sit under its own grandchild, nor under itself; a parent is of the same kind.
    $this->put(dimUrl("dimensions/{$health->id}"), ['code' => 'HLT', 'name' => 'Health', 'parent_id' => $lab->id])->assertSessionHasErrors('parent_id');
    $this->put(dimUrl("dimensions/{$health->id}"), ['code' => 'HLT', 'name' => 'Health', 'parent_id' => $health->id])->assertSessionHasErrors('parent_id');
    $project = dimValue(DimensionValue::PROJECT, 'P1', 'Project');
    $this->put(dimUrl("dimensions/{$health->id}"), ['code' => 'HLT', 'name' => 'Health', 'parent_id' => $project->id])->assertSessionHasErrors('parent_id');
});

it('closes a project only with a reason and nothing left hanging on it, audits it, and refuses new manual entries once closed', function () {
    $project = dimValue(DimensionValue::PROJECT, 'WASH', 'Water project');
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Pump Co']));
    $close = fn (string $reason = 'Project ended') => $this->put(dimUrl("dimensions/{$project->id}"), ['code' => 'WASH', 'name' => 'Water project', 'active' => '0', 'reason' => $reason]);

    // An unpaid bill with spending on the project.
    $this->post(dimUrl('bills'), [
        'supplier_id' => $supplier->id, 'bill_date' => '2026-10-01',
        'lines' => [['account_id' => dimAccount('6900')->id, 'description' => 'Pump', 'amount' => '40', 'project_id' => $project->id]],
    ])->assertSessionHasNoErrors();
    $close()->assertSessionHasErrors('active');
    expect($this->asTenant('acme', fn () => $project->refresh()->active))->toBeTrue();

    // Paid: but a reason is still needed.
    $bill = $this->asTenant('acme', fn () => Bill::query()->sole());
    $this->asTenant('acme', fn () => $bill->forceFill(['paid_minor' => $bill->total_minor])->save());
    $this->put(dimUrl("dimensions/{$project->id}"), ['code' => 'WASH', 'name' => 'Water project', 'active' => '0'])->assertSessionHasErrors('reason');
    $close()->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $project->refresh()->active))->toBeFalse()
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'project.closed')->sole()->after))->toMatchArray(['reason' => 'Project ended']);

    // Closed: no new manual entry names it.
    dimEntry('2026-10-05', '6900', '1010', '5', ['project_id' => $project->id])->assertSessionHasErrors();

    // Reopened with a reason, audited; entries work again.
    $this->put(dimUrl("dimensions/{$project->id}"), ['code' => 'WASH', 'name' => 'Water project', 'active' => '1', 'reason' => 'Extension'])->assertSessionHasNoErrors();
    dimEntry('2026-10-05', '6900', '1010', '5', ['project_id' => $project->id])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'project.reopened')->count()))->toBe(1);
});

it('keeps the person who manages a value, and clears it when left empty', function () {
    $clinic = dimValue(DimensionValue::PROJECT, 'cln', 'Clinic');
    $this->put(dimUrl("dimensions/{$clinic->id}"), ['code' => 'CLN', 'name' => 'Clinic', 'manager' => ' Jane Doe '])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $clinic->fresh()->manager))->toBe('Jane Doe');

    $this->put(dimUrl("dimensions/{$clinic->id}"), ['code' => 'CLN', 'name' => 'Clinic', 'manager' => ''])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $clinic->fresh()->manager))->toBeNull();
});

it('tags entries, bills and reversals with department, location and output once they are switched on', function () {
    // Off: not offered.
    $this->post(dimUrl('dimensions'), ['kind' => 'department', 'code' => 'FIN', 'name' => 'Finance'])->assertSessionHasErrors('kind');

    enableDimensions(['department', 'location', 'output']);
    $department = dimValue(DimensionValue::DEPARTMENT, 'FIN', 'Finance');
    $location = dimValue(DimensionValue::LOCATION, 'JUBA', 'Juba');
    $output = dimValue(DimensionValue::OUTPUT, 'O1', 'Clinics equipped');
    $this->get(dimUrl('journals/create'))->assertInertia(fn (Assert $page) => $page->count('dimensions', 5));

    $tags = ['department_id' => $department->id, 'location_id' => $location->id, 'output_id' => $output->id];
    dimEntry('2026-10-03', '6200', '1010', '30', $tags, 'Tagged utilities')->assertSessionHasNoErrors();
    $line = $this->asTenant('acme', fn () => JournalLine::query()->where('debit_minor', 3000)->where('account_id', dimAccount('6200')->id)->sole());
    expect([$line->department_id, $line->location_id, $line->output_id])->toBe([$department->id, $location->id, $output->id]);

    // A location is not a department; a requirement is enforced and survives reversal.
    dimEntry('2026-10-03', '6200', '1010', '30', ['department_id' => $location->id])->assertSessionHasErrors('lines.0.department_id');
    requireKinds('6200', ['location']);
    dimEntry('2026-10-04', '6200', '1010', '10')->assertSessionHasErrors(['lines.0' => '6200 Utilities needs a location.']);
    $journal = $this->asTenant('acme', fn () => Journal::query()->where('memo', 'Tagged utilities')->sole());
    $this->post(dimUrl("journals/{$journal->id}/reverse"), ['entry_date' => '2026-10-05', 'reason' => 'Wrong'])->assertSessionHasNoErrors();
    $this->asTenant('acme', fn () => expect(JournalLine::query()->where('credit_minor', 3000)->where('account_id', dimAccount('6200')->id)->sole()->output_id)->toBe($output->id));

    // Profit and loss by department.
    $this->get(dimUrl('reports/profit-and-loss-by-dimension?by=department&from=2026-10-01&to=2026-10-31'))->assertOk();
});
