<?php

use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/**
 * An .xlsx download read back as CSV lines (numbers as PHP prints them:
 * 1000.0 → "1000", 6.5 → "6.5"), so tests can look for rows.
 */
function xlsxText(string $binary): string
{
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $binary);
    $reader = new Reader;
    $reader->open($path);
    $out = fopen('php://memory', 'w+');
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            fputcsv($out, array_map(fn ($value) => match (true) {
                $value === null => '',
                is_float($value) && floor($value) === $value => (string) (int) $value,
                default => (string) $value,
            }, $row->toArray()), escape: '');
        }
    }
    $reader->close();
    unlink($path);
    rewind($out);

    return stream_get_contents($out) ?: '';
}

const PAYROLL_ALL = [
    'finance.payroll.employees.view', 'finance.payroll.employees.manage', 'finance.payroll.pay.view', 'finance.payroll.pay.manage',
    'finance.payroll.settings', 'finance.payroll.runs.prepare', 'finance.payroll.runs.review', 'finance.payroll.runs.approve',
    'finance.payroll.runs.pay', 'finance.payroll.audit.view',
];

/**
 * Finance set up for the organization, with the South Sudan preset payroll
 * rules from 1 January 2026.
 */
function payrollSetUpRules(string $slug = 'acme'): void
{
    test()->setUpFinance($slug);
    test()->paymentLimit($slug);
    test()->post(test()->workspaceUrl($slug, 'payroll/settings/rules'), [
        'name' => 'South Sudan',
        'effective_from' => '2026-01-01',
        'bands' => [
            ['up_to' => '20000', 'rate' => '0'],
            ['up_to' => '40000', 'rate' => '5'],
            ['up_to' => '57000', 'rate' => '10'],
            ['up_to' => '90000', 'rate' => '15'],
            ['up_to' => null, 'rate' => '20'],
        ],
        'employee_rate' => '8',
        'employer_rate' => '17',
    ])->assertSessionHasNoErrors();
}

/**
 * @param  array<string, mixed>  $details
 */
function payrollEmployee(string $first, string $hiredOn = '2025-01-01', ?string $salary = '100000', array $details = []): Employee
{
    test()->post(test()->workspaceUrl('acme', 'payroll/employees'), [
        'first_name' => $first, 'last_name' => 'Deng', 'hired_on' => $hiredOn, 'pay_basis' => 'monthly', ...$details,
    ])->assertSessionHasNoErrors();
    $employee = test()->asTenant('acme', fn () => Employee::query()->where('first_name', $first)->sole());
    if ($salary !== null) {
        test()->post(test()->workspaceUrl('acme', "payroll/employees/{$employee->id}/pay"), ['effective_from' => $hiredOn, 'amount' => $salary])->assertSessionHasNoErrors();
    }

    return $employee;
}

/**
 * Journals the payroll posted, oldest first.
 *
 * @return list<array{type: string, reference: ?string, debit: int, reversed: bool}>
 */
function payrollJournals(): array
{
    return DB::table('journals')->where('source_app', 'payroll')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn ($journal) => [
            'type' => $journal->source_type,
            'reference' => $journal->source_reference,
            'debit' => (int) DB::table('journal_lines')->where('journal_id', $journal->id)->sum('debit_minor'),
            'reversed' => $journal->reversed_by_id !== null,
        ])->all();
}
