<?php

use App\Models\Account;
use App\Models\Bill;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\Supplier;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

const REPORTER = [
    'finance.accounts.view', 'finance.accounts.manage', 'finance.journals.view', 'finance.journals.post',
    'finance.reports.view', 'finance.periods.manage',
];

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->publishEventKeys();
    $this->setUpFinance('acme');
    // Below the limit, money leaving a bank posts directly: these books are set up with it.
    $this->paymentLimit('acme');
    $this->actingAsMember('acme', REPORTER);
});

function reportUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function accountIdFor(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

function entry(string $date, string $debit, string $credit, string $amount, string $memo = 'Entry'): void
{
    test()->post(reportUrl('journals'), [
        'entry_date' => $date,
        'memo' => $memo,
        'lines' => [
            ['account_id' => accountIdFor($debit), 'debit' => $amount],
            ['account_id' => accountIdFor($credit), 'credit' => $amount],
        ],
    ])->assertSessionHasNoErrors();
}

function invoiceEvent(string $number, string $issued, ?string $due, int $total, string $customer = 'Akol Stores'): void
{
    test()->sendEvent('finance.invoice.issued', "sale:{$number}:invoice", [
        'invoice_number' => $number, 'branch_id' => null, 'customer_reference' => $customer, 'currency' => 'SSP',
        'total_minor' => $total, 'tax_minor' => 0, 'due_on' => $due,
        'lines' => [['description' => 'Goods', 'quantity' => 1, 'amount_minor' => $total, 'revenue_account' => null]],
    ], occurredAt: "{$issued}T09:00:00+00:00")->assertCreated();
}

it('lists the general ledger with opening, running and closing balances', function () {
    entry('2026-09-30', '1010', '3000', '1000', 'Capital');
    entry('2026-10-05', '6000', '1010', '300', 'Rent');
    entry('2026-10-07', '6200', '1010', '50', 'Power');

    $this->get(reportUrl('reports/general-ledger?from=2026-10-01&to=2026-10-31'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/general-ledger')
            ->where('debitMinor', 35000)
            ->where('creditMinor', 35000)
            ->where('accounts.0.code', '1010')
            ->where('accounts.0.openingMinor', 100000)
            ->where('accounts.0.lines.0.balanceMinor', 70000)
            ->where('accounts.0.lines.1.balanceMinor', 65000)
            ->where('accounts.0.closingMinor', 65000)
            // Equity had no movement but a balance.
            ->where('accounts.1.code', '3000')
            ->where('accounts.1.lines', [])
            ->has('accounts', 4));

    $this->get(reportUrl('reports/general-ledger?from=2026-10-01&to=2026-10-31&account='.accountIdFor('6000')))
        ->assertInertia(fn (Assert $page) => $page->has('accounts', 1)->where('accounts.0.closingMinor', 30000));

    $csv = xlsxText($this->get(reportUrl('reports/general-ledger?from=2026-10-01&to=2026-10-31&export=lines'))
        ->assertOk()
        ->assertHeader('Content-Type', XlsxExport::CONTENT_TYPE)
        ->streamedContent());

    expect($csv)->toContain('1010,"Bank account",2026-10-01,,"Opening balance",,,,,1000')
        ->and($csv)->toContain('"Closing balance",,,0,350,650');
});

it('ages receivables by days past due and agrees with the receivable account', function () {

    invoiceEvent('S-1', '2026-10-15', '2026-11-14', 10000);             // not yet due
    invoiceEvent('S-2', '2026-09-01', '2026-09-30', 20000);             // 20 days
    invoiceEvent('S-3', '2026-06-01', null, 30000, 'Mary Deng');         // 141 days, from its date
    $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00'));

    $this->get(reportUrl('reports/aged-receivables'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/aged')
            ->where('totals.currentMinor', 10000)
            ->where('totals.days30Minor', 20000)
            ->where('totals.olderMinor', 30000)
            ->where('totals.totalMinor', 60000)
            ->where('accountMinor', 60000)
            ->where('differenceMinor', 0)
            ->where('parties.0.party', 'Akol Stores')
            ->where('parties.0.totalMinor', 30000)
            ->where('documents.0.number', 'S-3')
            ->where('documents.0.daysOverdue', 141));

    // Money in the account that is on no invoice shows as the difference.
    entry('2026-10-01', '1200', '3900', '5', 'Opening receivable');
    $this->get(reportUrl('reports/aged-receivables'))
        ->assertInertia(fn (Assert $page) => $page->where('accountMinor', 60500)->where('differenceMinor', 500));

    expect(xlsxText($this->get(reportUrl('reports/aged-receivables?export=documents'))->streamedContent()))
        ->toContain('"Mary Deng",S-3,2026-06-01,,141,300,300');
});

it('ages payables from bills, less what was paid', function () {

    $this->sendEvent('finance.bill.received', 'goods_receipt:1', [
        'bill_number' => 'GRN-1', 'supplier_name' => 'Juba Medical Supplies', 'currency' => 'SSP',
        'total_minor' => 40000, 'tax_minor' => 0, 'received_on' => '2026-10-12', 'due_on' => '2026-11-11',
        'lines' => [['description' => 'Amoxicillin', 'quantity' => 100, 'amount_minor' => 40000, 'expense_account' => null]],
    ])->assertCreated();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));

    $this->get(reportUrl('reports/aged-payables'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('kind', 'payables')
            ->where('totals.days60Minor', 40000)
            ->where('accountMinor', 40000)
            ->where('differenceMinor', 0)
            ->where('parties.0.party', 'Juba Medical Supplies'));
});

it('builds the cash flow statement from profit to the change in bank and cash', function () {
    entry('2026-01-01', '1010', '1000', '0.01', 'Float');          // between cash accounts: no flow
    entry('2026-01-02', '1010', '3000', '5000', 'Owner capital');  // financing
    entry('2026-01-03', '1200', '4000', '1000', 'Sale on credit'); // profit, receivable up
    entry('2026-01-04', '1010', '1200', '600', 'Customer pays');   // receivable down
    entry('2026-01-05', '1500', '1010', '2000', 'Equipment');      // investing
    entry('2026-01-06', '6000', '2000', '300', 'Rent on account'); // profit down, payable up

    $this->get(reportUrl('reports/cash-flow?from=2026-01-01&to=2026-12-31'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/cash-flow')
            ->where('profitMinor', 70000)
            ->where('operating.0.code', '1200')
            ->where('operating.0.amountMinor', -40000)
            ->where('operating.1.code', '2000')
            ->where('operating.1.amountMinor', 30000)
            ->where('operatingMinor', 60000)
            ->where('investingMinor', -200000)
            ->where('financingMinor', 500000)
            ->where('netChangeMinor', 360000)
            ->where('openingCashMinor', 0)
            ->where('closingCashMinor', 360000));

    // The accountant moves equipment into operating activities.
    $equipment = $this->asTenant('acme', fn () => Account::query()->where('code', '1500')->sole());
    $this->put(reportUrl("accounts/{$equipment->id}"), [
        'code' => '1500', 'name' => 'Equipment', 'type' => 'asset', 'cash_flow' => 'operating', 'active' => true,
    ])->assertSessionHasNoErrors();

    $this->get(reportUrl('reports/cash-flow?from=2026-01-01&to=2026-12-31'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('investingMinor', 0)
            ->where('operatingMinor', -140000)
            ->where('netChangeMinor', 360000));
});

it('leaves a year-end close out of the cash flow', function () {
    $this->post(reportUrl('periods/years'), ['starts_on' => '2026-01-01', 'months' => 12]);
    entry('2026-03-01', '1010', '4000', '800', 'Cash sale');
    $year = $this->asTenant('acme', fn () => FiscalYear::query()->sole());
    $this->post(reportUrl("periods/years/{$year->id}/close"))->assertSessionHasNoErrors();

    $this->get(reportUrl('reports/cash-flow?from=2026-01-01&to=2026-12-31'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('profitMinor', 80000)
            ->where('financing', [])
            ->where('netChangeMinor', 80000)
            ->where('closingCashMinor', 80000));
});

it('compares profit and loss with the previous period and the same period last year', function () {
    entry('2025-10-10', '1010', '4000', '400', 'Last year');
    entry('2026-09-10', '1010', '4000', '300', 'Last month');
    entry('2026-10-10', '1010', '4000', '500', 'This month');
    entry('2026-10-11', '6000', '1010', '100', 'Rent');

    $this->get(reportUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&compare=previous_period'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('compareLabel', '2026-09-01 to 2026-09-30')
            ->where('revenue.0.amountMinor', 50000)
            ->where('revenue.0.compareMinor', 30000)
            // In this period only: compared with zero.
            ->where('expenses.0.compareMinor', 0)
            ->where('compare.profitMinor', 30000)
            ->where('profitMinor', 40000));

    $this->get(reportUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&compare=previous_year'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('compareLabel', '2025-10-01 to 2025-10-31')
            ->where('compare.revenueMinor', 40000));

    $this->get(reportUrl('reports/profit-and-loss?compare=yesterday'))->assertSessionHasErrors('compare');

    expect(xlsxText($this->get(reportUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&compare=previous_period&export=statement'))->streamedContent()))
        ->toContain('Section,Code,Account,Amount,"Compared with"')
        ->toContain('Revenue,4000,"Sales revenue",500,300');
});

it('compares the balance sheet with the end of the previous month', function () {
    entry('2026-09-10', '1010', '3000', '1000', 'Capital');
    entry('2026-10-10', '1010', '4000', '250', 'Sale');

    $this->get(reportUrl('reports/balance-sheet?as_of=2026-10-20&compare=previous_month'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('compareLabel', '2026-09-30')
            ->where('assets.0.amountMinor', 125000)
            ->where('assets.0.compareMinor', 100000)
            ->where('compare.earningsMinor', 0)
            ->where('earningsMinor', 25000));
});

it('downloads the trial balance, and keeps reports from members without the permission', function () {
    entry('2026-10-01', '1010', '3000', '1000', 'Capital');

    expect(xlsxText($this->get(reportUrl('reports/trial-balance?as_of=2026-10-31&export=accounts'))->streamedContent()))
        ->toContain('Code,Account,Type,Debit,Credit')
        ->toContain('1010,"Bank account",asset,1000,0');

    $this->actingAsMember('acme', ['finance.journals.view']);
    foreach (['cash-flow', 'general-ledger', 'aged-receivables', 'aged-payables'] as $report) {
        $this->get(reportUrl("reports/{$report}"))->assertForbidden();
    }
});

it('works out financial ratios from the statements, next to the period before', function () {
    entry('2026-10-01', '1010', '3000', '10000', 'Capital');
    entry('2026-10-02', '1010', '2500', '5000', 'Loan');
    entry('2026-10-03', '1500', '1010', '4000', 'Equipment');
    entry('2026-10-04', '1400', '2000', '3000', 'Stock on credit');
    entry('2026-10-10', '1200', '4000', '6000', 'Sale on credit');
    entry('2026-10-10', '5000', '1400', '2000', 'Cost of the sale');
    entry('2026-10-15', '6000', '1010', '1000', 'Rent');

    $this->get(reportUrl('reports/ratios?from=2026-10-01&to=2026-10-31'))->assertInertia(fn (Assert $page) => $page
        ->component('reports/ratios')
        ->where('report.days', 31)
        // Bank 10,000 + receivable 6,000 + inventory 1,000 current; equipment 4,000 not.
        ->where('report.figures.currentAssetsMinor', 1700000)
        ->where('report.figures.assetsMinor', 2100000)
        // Payable 3,000 current; the loan not.
        ->where('report.figures.currentLiabilitiesMinor', 300000)
        ->where('report.figures.liabilitiesMinor', 800000)
        // Capital and the month's profit, not yet closed.
        ->where('report.figures.equityMinor', 1300000)
        ->where('report.figures.costOfSalesMinor', 200000)
        ->where('report.ratios.current', 5.67)
        ->where('report.ratios.quick', 5.33)
        ->where('report.ratios.cash', 3.33)
        ->where('report.ratios.grossMargin', 66.7)
        ->where('report.ratios.netMargin', 50)
        ->where('report.ratios.returnOnAssets', 14.3)
        ->where('report.ratios.returnOnEquity', 23.1)
        ->where('report.ratios.debtToEquity', 0.62)
        ->where('report.ratios.debtRatio', 38.1)
        ->where('report.ratios.receivableDays', 31)
        ->where('report.ratios.payableDays', 46.5)
        ->where('report.ratios.inventoryDays', 15.5)
        // September had nothing: no ratio divides by zero.
        ->where('compare.from', '2026-09-01')
        ->where('compare.ratios.current', null)
        ->where('compare.ratios.grossMargin', null));

    $csv = xlsxText($this->get(reportUrl('reports/ratios?from=2026-10-01&to=2026-10-31&export=ratios'))->assertOk()->streamedContent());
    expect($csv)->toContain('"Current ratio (×)",5.67,')
        ->and($csv)->toContain('"Days payables outstanding",46.5,');
});

it('reads the cashbook from the ledger: bank and cash accounts only, receipts and payments with a running balance', function () {
    entry('2026-09-30', '1010', '3000', '1000', 'Capital');
    entry('2026-10-05', '6000', '1010', '300', 'Rent');
    entry('2026-10-06', '1200', '4000', '500', 'Sale on credit');

    $this->get(reportUrl('reports/cashbook?from=2026-10-01&to=2026-10-31'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/general-ledger')
            ->where('cashbook', true)
            ->has('accounts', 1)
            ->where('accounts.0.code', '1010')
            ->where('accounts.0.openingMinor', 100000)
            ->where('accounts.0.creditMinor', 30000)
            ->where('accounts.0.closingMinor', 70000)
            ->where('accounts.0.lines.0.balanceMinor', 70000));

    expect(xlsxText($this->get(reportUrl('reports/cashbook?from=2026-10-01&to=2026-10-31&export=lines'))->streamedContent()))
        ->toContain('"Opening balance"')->not->toContain('Sale on credit');

    $this->actingAsMember('acme', ['finance.journals.view']);
    $this->get(reportUrl('reports/cashbook'))->assertForbidden();
});

it('shows how equity moved: opening, the surplus, other movements and closing agree with the balance sheet', function () {
    entry('2026-09-30', '1010', '3000', '1000', 'Capital');
    entry('2026-10-05', '1010', '3000', '500', 'More capital');
    entry('2026-10-06', '1010', '4000', '300', 'Sales');
    entry('2026-10-07', '6000', '1010', '100', 'Rent');

    $this->get(reportUrl('reports/changes-in-equity?from=2026-10-01&to=2026-10-31'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/changes-in-equity')
            ->where('openingMinor', 100000)
            ->where('surplusMinor', 20000)
            ->where('otherMinor', 50000)
            ->where('closingMinor', 170000));

    expect(xlsxText($this->get(reportUrl('reports/changes-in-equity?from=2026-10-01&to=2026-10-31&export=statement'))->streamedContent()))
        ->toContain('3000')->toContain('1700');

    $this->actingAsMember('acme', ['finance.journals.view']);
    $this->get(reportUrl('reports/changes-in-equity'))->assertForbidden();
});

it('lists the accounts behind the statements, this period against the one before', function () {
    entry('2026-09-30', '1010', '3000', '1000', 'Capital');
    entry('2026-09-10', '6000', '1010', '40', 'Rent last month');
    entry('2026-10-06', '1010', '4000', '300', 'Sales');
    entry('2026-10-07', '6000', '1010', '100', 'Rent');

    $this->get(reportUrl('reports/schedules?from=2026-10-01&to=2026-10-31'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/schedules')
            ->where('balance.0.key', 'assets')
            ->where('balance.0.rows.0.code', '1010')
            ->where('balance.0.rows.0.openingMinor', 96000)
            ->where('balance.0.rows.0.movementMinor', 20000)
            ->where('balance.0.rows.0.closingMinor', 116000)
            ->where('period.1.key', 'expenses')
            ->where('period.1.rows.0.currentMinor', 10000)
            ->where('period.1.rows.0.previousMinor', 4000));

    expect(xlsxText($this->get(reportUrl('reports/schedules?from=2026-10-01&to=2026-10-31&export=schedules'))->streamedContent()))
        ->toContain('Expenditure')->toContain('1160');

    $this->actingAsMember('acme', ['finance.journals.view']);
    $this->get(reportUrl('reports/schedules'))->assertForbidden();
});

it('exports any Excel report as a PDF from the same route and permission', function () {
    entry('2026-10-01', '1010', '3000', '1000', 'Capital');

    $response = $this->get(reportUrl('reports/trial-balance?as_of=2026-10-31&export=accounts&format=pdf'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
    expect(substr($response->streamedContent(), 0, 5))->toBe('%PDF-');

    $this->actingAsMember('acme', ['finance.journals.view']);
    $this->get(reportUrl('reports/trial-balance?as_of=2026-10-31&export=accounts&format=pdf'))->assertForbidden();
});

it('forecasts cash week by week from the balance and what is due, without posting anything', function () {
    entry('2026-10-01', '1010', '3000', '1000', 'Capital');
    invoiceEvent('S-1', '2026-10-15', '2026-10-20', 5000);   // overdue: first week
    invoiceEvent('S-2', '2026-10-15', '2026-11-07', 20000);  // 7 days ahead: second week
    invoiceEvent('S-3', '2026-10-15', '2027-06-01', 99000);  // beyond the horizon
    $this->travelTo('2026-10-31 09:00');
    $journals = $this->asTenant('acme', fn () => Journal::query()->count());

    $this->get(reportUrl('reports/cash-forecast'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/cash-forecast')
            ->where('openingMinor', 100000)
            ->has('weeks', 13)
            ->where('weeks.0.invoicesMinor', 5000)
            ->where('weeks.0.closingMinor', 105000)
            ->where('weeks.1.invoicesMinor', 20000)
            ->where('totals.invoicesMinor', 25000)
            ->where('closingMinor', 125000));
    $this->get(reportUrl('reports/cash-forecast?weeks=2'))->assertInvalid('weeks');
    expect($this->asTenant('acme', fn () => Journal::query()->count()))->toBe($journals);

    $this->actingAsMember('acme', ['finance.journals.view']);
    $this->get(reportUrl('reports/cash-forecast'))->assertForbidden();
});

it('shows profit and loss on a cash basis: money in and out, invoices as they are paid, accruals left out', function () {
    $this->actingAsMember('acme', [...REPORTER, 'finance.receivables.view', 'finance.receivables.manage', 'finance.receipts.record']);
    invoiceEvent('INV-1', '2026-09-10', null, 100000);
    $invoice = $this->asTenant('acme', fn () => Invoice::query()->sole());
    entry('2026-10-05', '6000', '1010', '300', 'Rent paid');
    entry('2026-10-06', '6200', '3000', '50', 'Power accrued, not paid');
    $this->post(reportUrl("invoices/{$invoice->id}/payments"), ['account_id' => accountIdFor('1010'), 'method' => 'bank_transfer', 'amount' => '400', 'received_on' => '2026-10-15'])->assertSessionHasNoErrors();

    $cash = fn (string $from, string $to) => $this->get(reportUrl("reports/profit-and-loss?from={$from}&to={$to}&basis=cash"));

    $cash('2026-09-01', '2026-09-30')->assertOk()->assertInertia(fn (Assert $page) => $page->where('basis', 'cash')->where('revenueMinor', 0)->where('expensesMinor', 0));
    $cash('2026-10-01', '2026-10-31')->assertInertia(fn (Assert $page) => $page->where('revenueMinor', 40000)->where('expensesMinor', 30000)->where('profitMinor', 10000));
    // Accrual: the whole invoice in September, the accrued power bill in October.
    $this->get(reportUrl('reports/profit-and-loss?from=2026-09-01&to=2026-09-30'))->assertInertia(fn (Assert $page) => $page->where('basis', 'accrual')->where('revenueMinor', 100000));
    $this->get(reportUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31'))->assertInertia(fn (Assert $page) => $page->where('expensesMinor', 35000));
});

it('refuses the cash basis with a dimension filter, and needs the report permission', function () {
    $this->get(reportUrl('reports/profit-and-loss?basis=cash&cost_centre=none'))->assertSessionHasErrors('basis');

    $this->actingAsMember('acme', ['finance.journals.view'], user: $this->platformUser(['name' => 'No reports']));
    $this->get(reportUrl('reports/profit-and-loss?basis=cash'))->assertForbidden();
});

it('counts a bill on the cash basis when it is paid, in proportion', function () {
    $this->paymentLimit('acme');
    $this->actingAsMember('acme', [...REPORTER, 'finance.payables.view', 'finance.bills.manage', 'finance.payments.view', 'finance.payments.prepare', 'finance.payments.disburse']);
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Power company']));
    $this->post(reportUrl('bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-09-05', 'due_on' => '2026-10-31', 'lines' => [
        ['account_id' => accountIdFor('6200'), 'description' => 'Electricity', 'amount' => '1000'],
    ]])->assertSessionHasNoErrors();
    $bill = $this->asTenant('acme', fn () => Bill::query()->sole());
    $this->payThroughRequest([
        'kind' => 'supplier', 'supplier_id' => $supplier->id, 'account_id' => accountIdFor('1010'), 'amount' => '250',
        'pay_on' => '2026-10-15', 'allocations' => [$bill->id => '250'],
    ])->assertSessionHasNoErrors();

    $this->get(reportUrl('reports/profit-and-loss?from=2026-09-01&to=2026-09-30&basis=cash'))->assertInertia(fn (Assert $page) => $page->where('expensesMinor', 0));
    $this->get(reportUrl('reports/profit-and-loss?from=2026-10-01&to=2026-10-31&basis=cash'))->assertInertia(fn (Assert $page) => $page->where('expensesMinor', 25000));
    $this->get(reportUrl('reports/profit-and-loss?from=2026-09-01&to=2026-09-30'))->assertInertia(fn (Assert $page) => $page->where('expensesMinor', 100000));
});

it('splits expenses into direct, indirect and unclassified, and only expense accounts can be classified', function () {
    entry('2026-09-30', '1010', '3000', '10000');
    entry('2026-10-05', '6000', '1010', '300');
    entry('2026-10-07', '6200', '1010', '100');
    entry('2026-10-08', '6100', '1010', '600');
    $account = fn (string $code) => $this->asTenant('acme', fn () => Account::query()->where('code', $code)->sole());
    $classify = fn (string $code, string $nature) => $this->put(reportUrl('accounts/'.accountIdFor($code)), [
        'code' => $code, 'name' => $account($code)->name, 'type' => $account($code)->type->value, 'cost_nature' => $nature,
    ])->assertSessionHasNoErrors();
    $classify('6000', 'indirect');
    $classify('6100', 'direct');

    $this->get(reportUrl('reports/direct-indirect?from=2026-10-01&to=2026-10-31'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('reports/direct-indirect')
            ->where('totals.direct', 60000)->where('totals.indirect', 30000)->where('totals.unclassified', 10000)
            ->where('totalMinor', 100000)->where('indirectBp', 3000));

    $this->post(reportUrl('accounts'), ['code' => '1900', 'name' => 'Deposits', 'type' => 'asset', 'cost_nature' => 'direct'])->assertSessionHasNoErrors();
    expect($account('1900')->cost_nature)->toBeNull();
    $this->put(reportUrl('accounts/'.accountIdFor('6000')), ['code' => '6000', 'name' => 'Rent', 'type' => 'expense', 'cost_nature' => 'other'])->assertSessionHasErrors('cost_nature');
    $this->actingAsMember('acme', ['finance.journals.view'], user: $this->platformUser(['name' => 'No reports']));
    $this->get(reportUrl('reports/direct-indirect'))->assertForbidden();
});
