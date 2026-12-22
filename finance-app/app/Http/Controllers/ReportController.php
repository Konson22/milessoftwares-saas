<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Finance\Balances;
use App\Finance\CashForecast;
use App\Finance\Money;
use App\Finance\Ratios;
use App\Finance\Reports;
use App\Finance\Statements;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Financial statements and the accountant's reports. Each report also
 * downloads its tables as Excel (.xlsx) (?export=<table>).
 */
class ReportController extends Controller
{
    public function trialBalance(Request $request, Statements $statements): Response|StreamedResponse
    {
        $asOf = $this->asOf($request);
        $dimensions = $this->dimensionFilter($request);
        $report = $statements->trialBalance($asOf, $dimensions);

        if ($this->export($request, ['accounts'])) {
            return XlsxExport::download("trial-balance-{$asOf->toDateString()}", [
                'Code' => 'code', 'Account' => 'name', 'Type' => 'type', 'Debit' => 'debitMinor', 'Credit' => 'creditMinor',
            ], $report['rows']);
        }

        return Inertia::render('reports/trial-balance', [
            'asOf' => $asOf->toDateString(),
            ...$this->dimensionProps($dimensions),
        ] + $report);
    }

    public function profitAndLoss(Request $request, Statements $statements): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $compare = $this->compare($request, ['previous_period', 'previous_year']);
        $dimensions = $this->dimensionFilter($request);
        $cash = $request->query('basis') === 'cash';
        if ($cash && $dimensions !== []) {
            throw ValidationException::withMessages(['basis' => 'The cash basis cannot be filtered by cost centre or project: choose one or the other.']);
        }
        $report = $statements->profitAndLoss($from, $to, $dimensions, $cash);
        $previous = null;

        if ($compare !== null) {
            $previous = $compare === 'previous_year'
                ? [$from->subYearNoOverflow(), $to->subYearNoOverflow()]
                : $this->previousPeriod($from, $to);
            $report = Statements::compared($report, $statements->profitAndLoss($previous[0], $previous[1], $dimensions, $cash), ['revenue', 'expenses']);
        }

        if ($this->export($request, ['statement'])) {
            return XlsxExport::download("profit-and-loss-{$from->toDateString()}-{$to->toDateString()}", $this->statementColumns($compare !== null), [
                ...$this->sectionRows('Revenue', $report['revenue']),
                ...$this->sectionRows('Expenses', $report['expenses']),
            ]);
        }

        return Inertia::render('reports/profit-and-loss', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'compareWith' => $compare,
            'basis' => $cash ? 'cash' : 'accrual',
            ...$this->dimensionProps($dimensions),
            'compareLabel' => $previous === null ? null : "{$previous[0]->toDateString()} to {$previous[1]->toDateString()}",
        ] + $report);
    }

    public function profitAndLossByDimension(Request $request, Statements $statements): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $kind = $request->validate(['by' => ['nullable', Rule::in(DimensionValue::enabledKinds())]])['by'] ?? DimensionValue::COST_CENTRE;
        $report = $statements->profitAndLossBy($kind, $from, $to);

        if ($this->export($request, ['statement'])) {
            $columns = ['Section' => 'section', 'Code' => 'code', 'Account' => 'name'];
            foreach ($report['columns'] as $column) {
                $columns[$column['label']] = "{$column['id']}Minor";
            }
            $columns['Total'] = 'amountMinor';
            $flatten = fn (string $section, array $rows) => array_map(fn (array $row) => [
                'section' => $section, 'code' => $row['code'], 'name' => $row['name'], 'amountMinor' => $row['amountMinor'],
            ] + array_combine(
                array_map(fn (array $column) => "{$column['id']}Minor", $report['columns']),
                array_map(fn (array $column) => $row['amounts'][$column['id']] ?? 0, $report['columns']),
            ), $rows);

            return XlsxExport::download("profit-and-loss-by-{$kind}-{$from->toDateString()}-{$to->toDateString()}", $columns, [
                ...$flatten('Revenue', $report['revenue']),
                ...$flatten('Expenses', $report['expenses']),
            ]);
        }

        return Inertia::render('reports/profit-and-loss-by-dimension', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'by' => $kind,
            'kinds' => array_map(fn (string $kind) => ['kind' => $kind, 'label' => DimensionValue::kindLabel($kind)], DimensionValue::enabledKinds()),
        ] + $report);
    }

    /**
     * Expenses split into direct, indirect and not yet classified (RFQ 5.2.11), with the indirect share.
     */
    public function directIndirect(Request $request, Statements $statements): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $nature = Account::query()->where('type', AccountType::Expense)->pluck('cost_nature', 'id');
        $groups = ['direct' => [], 'indirect' => [], 'unclassified' => []];
        foreach ($statements->profitAndLoss($from, $to)['expenses'] as $row) {
            $groups[$nature[$row['id']] ?? 'unclassified'][] = $row;
        }
        $totals = array_map(fn (array $rows) => array_sum(array_column($rows, 'amountMinor')), $groups);
        $totalMinor = array_sum($totals);

        if ($this->export($request, ['statement'])) {
            return XlsxExport::download("direct-indirect-{$from->toDateString()}-{$to->toDateString()}", $this->statementColumns(false), [
                ...$this->sectionRows('Direct', $groups['direct']),
                ...$this->sectionRows('Indirect', $groups['indirect']),
                ...$this->sectionRows('Not classified', $groups['unclassified']),
            ]);
        }

        return Inertia::render('reports/direct-indirect', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'groups' => $groups,
            'totals' => $totals,
            'totalMinor' => $totalMinor,
            // Basis points of all spending, so the page and the tests agree on rounding.
            'indirectBp' => $totalMinor === 0 ? 0 : intdiv($totals['indirect'] * 10000, $totalMinor),
        ]);
    }

    public function balanceSheet(Request $request, Statements $statements): Response|StreamedResponse
    {
        $asOf = $this->asOf($request);
        $compare = $this->compare($request, ['previous_month', 'previous_year']);
        $report = $statements->balanceSheet($asOf);
        $previous = null;

        if ($compare !== null) {
            $previous = $compare === 'previous_year' ? $asOf->subYearNoOverflow() : $asOf->startOfMonth()->subDay();
            $report = Statements::compared($report, $statements->balanceSheet($previous), ['assets', 'liabilities', 'equity']);
        }

        if ($this->export($request, ['statement'])) {
            return XlsxExport::download("balance-sheet-{$asOf->toDateString()}", $this->statementColumns($compare !== null), [
                ...$this->sectionRows('Assets', $report['assets']),
                ...$this->sectionRows('Liabilities', $report['liabilities']),
                ...$this->sectionRows('Equity', $report['equity']),
                ['section' => 'Equity', 'code' => '', 'name' => 'Current earnings', 'amountMinor' => $report['earningsMinor'], 'compareMinor' => $report['compare']['earningsMinor'] ?? null],
            ]);
        }

        return Inertia::render('reports/balance-sheet', [
            'asOf' => $asOf->toDateString(),
            'compareWith' => $compare,
            'compareLabel' => $previous?->toDateString(),
        ] + $report);
    }

    public function changesInEquity(Request $request, Statements $statements): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $report = $statements->changesInEquity($from, $to);

        if ($this->export($request, ['statement'])) {
            return XlsxExport::download("changes-in-equity-{$from->toDateString()}-{$to->toDateString()}", [
                'Code' => 'code', 'Account' => 'name', 'Opening' => 'openingMinor', 'Movement' => 'movementMinor', 'Closing' => 'closingMinor',
            ], [
                ...$report['rows'],
                ['code' => '', 'name' => 'Total equity (of which surplus for the period: '.Money::toMajor($report['surplusMinor']).')', 'openingMinor' => $report['openingMinor'], 'movementMinor' => $report['closingMinor'] - $report['openingMinor'], 'closingMinor' => $report['closingMinor']],
            ]);
        }

        return Inertia::render('reports/changes-in-equity', ['from' => $from->toDateString(), 'to' => $to->toDateString()] + $report);
    }

    public function schedules(Request $request, Statements $statements): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $report = $statements->schedules($from, $to);

        if ($this->export($request, ['schedules'])) {
            $rows = [];
            foreach ($report['balance'] as $section) {
                foreach ($section['rows'] as $row) {
                    $rows[] = ['section' => $section['title'], 'code' => $row['code'], 'name' => $row['name'], 'firstMinor' => $row['openingMinor'], 'secondMinor' => $row['closingMinor']];
                }
            }
            foreach ($report['period'] as $section) {
                foreach ($section['rows'] as $row) {
                    $rows[] = ['section' => $section['title'], 'code' => $row['code'], 'name' => $row['name'], 'firstMinor' => $row['previousMinor'], 'secondMinor' => $row['currentMinor']];
                }
            }

            // Assets, liabilities, equity: opening then closing. Income and expenditure: previous period then this one.
            return XlsxExport::download("schedules-{$from->toDateString()}-{$to->toDateString()}", [
                'Section' => 'section', 'Code' => 'code', 'Account' => 'name', 'Opening / previous period' => 'firstMinor', 'Closing / this period' => 'secondMinor',
            ], $rows);
        }

        return Inertia::render('reports/schedules', ['from' => $from->toDateString(), 'to' => $to->toDateString()] + $report);
    }

    public function cashForecast(Request $request, CashForecast $forecast): Response|StreamedResponse
    {
        $weeks = (int) ($request->validate(['weeks' => ['nullable', 'integer', 'between:4,26']])['weeks'] ?? CashForecast::DEFAULT_WEEKS);
        $report = $forecast->forecast(CarbonImmutable::today(), $weeks);

        if ($this->export($request, ['forecast'])) {
            return XlsxExport::download('cash-forecast-'.CarbonImmutable::today()->toDateString(), [
                'From' => 'from', 'To' => 'to', 'Invoices due' => 'invoicesMinor', 'Grant instalments' => 'grantsMinor',
                'Bills due' => 'billsMinor', 'Payments waiting' => 'requestsMinor', 'Net' => 'netMinor', 'Forecast balance' => 'closingMinor',
            ], $report['weeks']);
        }

        return Inertia::render('reports/cash-forecast', ['weeksAhead' => $weeks] + $report);
    }

    public function cashFlow(Request $request, Reports $reports): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $report = $reports->cashFlow($from, $to);

        if ($this->export($request, ['statement'])) {
            return XlsxExport::download("cash-flow-{$from->toDateString()}-{$to->toDateString()}", $this->statementColumns(false), [
                ['section' => 'Operating activities', 'code' => '', 'name' => 'Net profit', 'amountMinor' => $report['profitMinor']],
                ...$this->sectionRows('Operating activities', $report['operating']),
                ...$this->sectionRows('Investing activities', $report['investing']),
                ...$this->sectionRows('Financing activities', $report['financing']),
                ['section' => '', 'code' => '', 'name' => 'Net change in cash', 'amountMinor' => $report['netChangeMinor']],
                ['section' => '', 'code' => '', 'name' => 'Cash at the start', 'amountMinor' => $report['openingCashMinor']],
                ['section' => '', 'code' => '', 'name' => 'Cash at the end', 'amountMinor' => $report['closingCashMinor']],
            ]);
        }

        return Inertia::render('reports/cash-flow', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ] + $report);
    }

    /**
     * Ratios for the period, next to the same ratios for the period before.
     */
    public function ratios(Request $request, Ratios $ratios): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $previous = $this->previousPeriod($from, $to);
        $report = $ratios->for($from, $to);
        $compare = $ratios->for($previous[0], $previous[1]);

        if ($this->export($request, ['ratios'])) {
            $rows = [];
            foreach ($report['ratios'] as $key => $value) {
                $rows[] = ['ratio' => Ratios::LABELS[$key] ?? $key, 'value' => $value, 'previous' => $compare['ratios'][$key]];
            }

            return XlsxExport::download("ratios-{$from->toDateString()}-{$to->toDateString()}", ['Ratio' => 'ratio', $report['to'] => 'value', $compare['to'] => 'previous'], $rows);
        }

        return Inertia::render('reports/ratios', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'report' => $report,
            'compare' => $compare,
        ]);
    }

    public function cashbook(Request $request, Reports $reports): Response|StreamedResponse
    {
        return $this->generalLedger($request, $reports, true);
    }

    public function generalLedger(Request $request, Reports $reports, bool $cashbook = false): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfMonth());
        $accountId = $request->validate(['account' => ['nullable', 'uuid', $this->ours('accounts')]])['account'] ?? null;
        $report = $reports->generalLedger($from, $to, $accountId, $cashbook);

        if ($this->export($request, ['lines'])) {
            $rows = [];
            foreach ($report['accounts'] as $account) {
                $rows[] = ['code' => $account['code'], 'account' => $account['name'], 'date' => $from->toDateString(), 'memo' => 'Opening balance', 'balanceMinor' => $account['openingMinor']];
                foreach ($account['lines'] as $line) {
                    $rows[] = ['code' => $account['code'], 'account' => $account['name']] + $line;
                }
                $rows[] = ['code' => $account['code'], 'account' => $account['name'], 'date' => $to->toDateString(), 'memo' => 'Closing balance', 'debitMinor' => $account['debitMinor'], 'creditMinor' => $account['creditMinor'], 'balanceMinor' => $account['closingMinor']];
            }

            return XlsxExport::download(($cashbook ? 'cashbook' : 'general-ledger')."-{$from->toDateString()}-{$to->toDateString()}", [
                'Code' => 'code', 'Account' => 'account', 'Date' => 'date', 'Journal' => 'number', 'Memo' => 'memo',
                'Line' => 'description', 'From' => 'source', 'Debit' => 'debitMinor', 'Credit' => 'creditMinor', 'Balance' => 'balanceMinor',
            ], $rows);
        }

        return Inertia::render('reports/general-ledger', [
            'cashbook' => $cashbook,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'account' => $accountId,
            'accountOptions' => Account::query()->orderBy('code')->get()->filter(fn (Account $account) => ! $cashbook || $account->isBank())->map(fn (Account $account) => ['id' => $account->id, 'label' => $account->label()])->values(),
            'limit' => Reports::LEDGER_LINES,
        ] + $report);
    }

    public function agedReceivables(Request $request, Reports $reports): Response|StreamedResponse
    {
        return $this->aged($request, 'receivables', $reports->agedReceivables(CarbonImmutable::today()));
    }

    public function agedPayables(Request $request, Reports $reports): Response|StreamedResponse
    {
        return $this->aged($request, 'payables', $reports->agedPayables(CarbonImmutable::today()));
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function aged(Request $request, string $kind, array $report): Response|StreamedResponse
    {
        $party = $kind === 'receivables' ? 'Customer' : 'Supplier';
        $buckets = ['Current' => 'currentMinor', '1–30 days' => 'days30Minor', '31–60 days' => 'days60Minor', '61–90 days' => 'days90Minor', 'Over 90 days' => 'olderMinor', 'Total' => 'totalMinor'];

        $export = $this->export($request, ['parties', 'documents']);
        if ($export === 'parties') {
            return XlsxExport::download("aged-{$kind}-{$report['asOf']}", [$party => 'party'] + $buckets, $report['parties']);
        }
        if ($export === 'documents') {
            return XlsxExport::download("aged-{$kind}-documents-{$report['asOf']}", [
                $party => 'party', 'Number' => 'number', 'Date' => 'date', 'Due' => 'dueOn', 'Days overdue' => 'daysOverdue',
                'Total' => 'totalMinor', 'Outstanding' => 'outstandingMinor',
            ], $report['documents']);
        }

        return Inertia::render('reports/aged', ['kind' => $kind] + $report);
    }

    /**
     * @param  list<array{id: string, code: string, name: string, amountMinor: int, compareMinor?: int}>  $rows
     * @return list<array<string, int|string>>
     */
    private function sectionRows(string $section, array $rows): array
    {
        return array_map(fn (array $row) => ['section' => $section] + $row, $rows);
    }

    /**
     * @return array<string, string>
     */
    private function statementColumns(bool $compare): array
    {
        return ['Section' => 'section', 'Code' => 'code', 'Account' => 'name', 'Amount' => 'amountMinor']
            + ($compare ? ['Compared with' => 'compareMinor'] : []);
    }

    /**
     * The same number of whole months before a period of whole months, else
     * the same number of days before it.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function previousPeriod(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from->day === 1 && $to->isSameDay($to->endOfMonth())) {
            $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;

            return [$from->subMonthsNoOverflow($months), $from->subDay()];
        }

        $days = (int) $from->diffInDays($to) + 1;

        return [$from->subDays($days), $from->subDay()];
    }

    /**
     * @param  list<string>  $options
     */
    private function compare(Request $request, array $options): ?string
    {
        $data = $request->validate(['compare' => ['nullable', Rule::in($options)]]);

        return $data['compare'] ?? null;
    }

    /**
     * ?cost_centre=, ?project=, ?activity=, ?fund=, ?grant=: a value's id (its
     * children count with it), or "none" for lines without one.
     *
     * @return array<string, string> kind => value id or Balances::NONE
     */
    private function dimensionFilter(Request $request): array
    {
        $data = $request->validate(array_fill_keys(DimensionValue::KINDS, ['nullable', 'string', 'max:36']));

        $filter = [];
        foreach (DimensionValue::KINDS as $kind) {
            $value = $data[$kind] ?? null;
            if ($value === null) {
                continue;
            }
            if ($value !== Balances::NONE && (! Str::isUuid($value) || ! DimensionValue::query()->ofKind($kind)->whereKey($value)->exists())) {
                throw ValidationException::withMessages([$kind => 'Choose a '.strtolower(DimensionValue::kindLabel($kind)).' from the list.']);
            }
            $filter[$kind] = $value;
        }

        return $filter;
    }

    /**
     * The chosen filter and every value of the kinds in use (closed ones too:
     * their past lines still report).
     *
     * @param  array<string, string>  $filter
     * @return array{dimensionFilter: object, dimensionOptions: list<array{kind: string, label: string, options: list<array{id: string, label: string}>}>}
     */
    private function dimensionProps(array $filter): array
    {
        return [
            // An object even when empty, so the page can read it by kind.
            'dimensionFilter' => (object) $filter,
            'dimensionOptions' => $this->dimensionOptions(closedToo: true),
        ];
    }

    /**
     * The table asked for with ?export=, if any.
     *
     * @param  list<string>  $tables
     */
    private function export(Request $request, array $tables): ?string
    {
        $data = $request->validate(['export' => ['nullable', Rule::in($tables)]]);

        return $data['export'] ?? null;
    }

    private function asOf(Request $request): CarbonImmutable
    {
        $data = $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']]);

        return isset($data['as_of']) ? CarbonImmutable::parse($data['as_of']) : CarbonImmutable::today();
    }
}
