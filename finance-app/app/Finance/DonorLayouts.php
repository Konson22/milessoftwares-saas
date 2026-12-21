<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\DonorLayout;
use App\Models\Grant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Donor-specific report layouts (RFQ 5.3.09). A layout maps a grant's spending
 * accounts to the donor's own categories (rows), each with the approved budget,
 * and reports budget, period, cumulative, variance and % spent, in the grant's
 * currency and the books'. It reads the same figures as the grant's donor report
 * (Grants::donorReport), so the totals agree; spending on an account no category
 * names shows in a last row, never silently dropped.
 */
class DonorLayouts
{
    /** Account codes of the standard chart per category. Edit the layout to map others. */
    public const TEMPLATES = [
        'eu' => [
            'name' => 'EU-style budget categories',
            'rows' => [
                'Human resources' => ['6100', '6110'],
                'Travel' => ['6620', '6530'],
                'Equipment and supplies' => ['6510', '6520'],
                'Local office' => ['6000', '6200', '6300'],
                'Other costs, services' => ['6610', '6540', '6630', '6640', '6700', '6900'],
            ],
        ],
        'usaid' => [
            'name' => 'USAID-style cost categories',
            'rows' => [
                'Personnel' => ['6100'],
                'Fringe benefits' => ['6110'],
                'Travel' => ['6620', '6530'],
                'Equipment' => ['6520'],
                'Supplies' => ['6510'],
                'Contractual' => ['6540', '6610', '6640', '6700'],
                'Other direct costs' => ['6000', '6200', '6300', '6630', '6900'],
                'Indirect costs' => [],
            ],
        ],
    ];

    public function __construct(private readonly Audit $audit, private readonly Grants $grants) {}

    public function fromTemplate(Grant $grant, string $template, User $by): DonorLayout
    {
        $definition = self::TEMPLATES[$template] ?? throw ValidationException::withMessages(['template' => 'Choose a layout.']);
        $byCode = Account::query()->pluck('id', 'code');
        $rows = [];
        foreach ($definition['rows'] as $category => $codes) {
            $rows[] = ['category' => $category, 'account_ids' => array_values(array_filter(array_map(fn (string $code) => $byCode[$code] ?? null, $codes))), 'budget_minor' => 0];
        }

        return $this->create($grant, $definition['name'], $template, $rows, $by);
    }

    /**
     * @param  list<array{category: string, account_ids: list<string>, budget_minor: int}>  $rows
     */
    public function create(Grant $grant, string $name, ?string $template, array $rows, User $by): DonorLayout
    {
        $rows = $this->clean($rows);

        return DB::transaction(function () use ($grant, $name, $template, $rows, $by) {
            $layout = DonorLayout::query()->create(['grant_id' => $grant->id, 'name' => $name, 'template' => $template, 'created_by' => $by->id]);
            $this->write($layout, $rows);
            $this->audit->record('donor_layout.created', $layout, null, ['grant' => $grant->id, 'name' => $name, 'rows' => count($rows)], $by);

            return $layout;
        });
    }

    /**
     * @param  list<array{category: string, account_ids: list<string>, budget_minor: int}>  $rows
     */
    public function update(DonorLayout $layout, string $name, array $rows, User $by): void
    {
        $rows = $this->clean($rows);
        DB::transaction(function () use ($layout, $name, $rows, $by) {
            $before = ['name' => $layout->name, 'rows' => $layout->rows()->get(['category', 'account_ids', 'budget_minor'])->toArray()];
            $layout->forceFill(['name' => $name])->save();
            $layout->rows()->delete();
            $this->write($layout, $rows);
            $this->audit->record('donor_layout.updated', $layout, $before, ['name' => $name, 'rows' => $rows], $by);
        });
    }

    public function delete(DonorLayout $layout, User $by): void
    {
        DB::transaction(function () use ($layout, $by) {
            $this->audit->record('donor_layout.deleted', $layout, ['name' => $layout->name], null, $by);
            $layout->rows()->delete();
            $layout->delete();
        });
    }

    /**
     * The layout's figures for a period. Amounts are in the grant's currency
     * (the books' when the grant has none) and in the books'; null where no
     * rate is on record.
     *
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, grantCurrency: string|null}
     */
    public function report(DonorLayout $layout, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $grant = $layout->grant()->with('dimension')->firstOrFail();
        $donor = $this->grants->donorReport($grant, $from, $to);
        $rate = $donor['position']['rate'] ?? null;
        $codes = Account::query()->pluck('code', 'id');
        $own = $grant->currency !== null;

        $spent = [];
        foreach ($donor['rows'] as $row) {
            $spent[$row['code']] = $row;
        }

        $lines = [];
        $claimed = [];
        foreach ($layout->rows as $row) {
            $period = ['b' => 0, 'g' => $own ? 0 : null];
            $toDate = ['b' => 0, 'g' => $own ? 0 : null];
            foreach ($row->account_ids as $accountId) {
                $code = $codes[$accountId] ?? null;
                if ($code === null || ! isset($spent[$code])) {
                    continue;
                }
                $claimed[$code] = true;
                $period['b'] += $spent[$code]['periodMinor'];
                $toDate['b'] += $spent[$code]['toDateMinor'];
                if ($own) {
                    $period['g'] = $period['g'] === null || $spent[$code]['periodInGrantMinor'] === null ? null : $period['g'] + $spent[$code]['periodInGrantMinor'];
                    $toDate['g'] = $toDate['g'] === null || $spent[$code]['toDateInGrantMinor'] === null ? null : $toDate['g'] + $spent[$code]['toDateInGrantMinor'];
                }
            }
            $lines[] = $this->line($row->category, $row->budget_minor, $period, $toDate, $own, $rate, $grant);
        }

        $rest = ['b' => 0, 'g' => $own ? 0 : null];
        $restTo = $rest;
        foreach ($spent as $code => $row) {
            if (isset($claimed[$code])) {
                continue;
            }
            $rest['b'] += $row['periodMinor'];
            $restTo['b'] += $row['toDateMinor'];
            if ($own) {
                $rest['g'] = $rest['g'] === null || $row['periodInGrantMinor'] === null ? null : $rest['g'] + $row['periodInGrantMinor'];
                $restTo['g'] = $restTo['g'] === null || $row['toDateInGrantMinor'] === null ? null : $restTo['g'] + $row['toDateInGrantMinor'];
            }
        }
        if ($rest['b'] !== 0 || $restTo['b'] !== 0) {
            $lines[] = $this->line('Not in any category', 0, $rest, $restTo, $own, $rate, $grant);
        }

        $sum = fn (string $key) => array_reduce($lines, fn (?int $carry, array $line) => $carry === null || $line[$key] === null ? null : $carry + $line[$key], 0);
        $total = ['category' => 'Total'];
        foreach (['budgetMinor', 'periodMinor', 'toDateMinor', 'varianceMinor', 'budgetBooksMinor', 'periodBooksMinor', 'toDateBooksMinor', 'varianceBooksMinor'] as $key) {
            $total[$key] = $sum($key);
        }
        $total['spent'] = self::percent($total['toDateMinor'], $total['budgetMinor']);

        return ['rows' => $lines, 'total' => $total, 'grantCurrency' => $grant->currency];
    }

    /**
     * @param  array{b: int, g: int|null}  $period
     * @param  array{b: int, g: int|null}  $toDate
     * @return array<string, mixed>
     */
    private function line(string $category, int $budget, array $period, array $toDate, bool $own, ?string $rate, Grant $grant): array
    {
        $periodG = $own ? $period['g'] : $period['b'];
        $toDateG = $own ? $toDate['g'] : $toDate['b'];
        $budgetBooks = $own ? ($rate === null ? null : Currencies::toBooks($budget, $grant->currency, $rate)) : $budget;

        return [
            'category' => $category,
            'budgetMinor' => $budget,
            'periodMinor' => $periodG,
            'toDateMinor' => $toDateG,
            'varianceMinor' => $toDateG === null ? null : $budget - $toDateG,
            'spent' => self::percent($toDateG, $budget),
            'budgetBooksMinor' => $budgetBooks,
            'periodBooksMinor' => $period['b'],
            'toDateBooksMinor' => $toDate['b'],
            'varianceBooksMinor' => $budgetBooks === null ? null : $budgetBooks - $toDate['b'],
        ];
    }

    private static function percent(?int $spent, ?int $budget): ?string
    {
        return $spent === null || $budget === null || $budget <= 0 ? null : number_format($spent * 100 / $budget, 1).'%';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{category: string, account_ids: list<string>, budget_minor: int}>
     */
    private function clean(array $rows): array
    {
        $clean = [];
        $taken = [];
        foreach ($rows as $row) {
            $category = trim((string) ($row['category'] ?? ''));
            if ($category === '') {
                continue;
            }
            $ids = array_values(array_unique(array_map('strval', $row['account_ids'] ?? [])));
            foreach ($ids as $id) {
                if (isset($taken[$id])) {
                    throw ValidationException::withMessages(['rows' => 'An account is in two categories: each account belongs to one.']);
                }
                $taken[$id] = true;
            }
            if ($ids !== [] && Account::query()->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['rows' => 'Choose accounts from the chart.']);
            }
            $budget = (int) ($row['budget_minor'] ?? 0);
            if ($budget < 0) {
                throw ValidationException::withMessages(['rows' => 'A budget cannot be negative.']);
            }
            $clean[] = ['category' => mb_substr($category, 0, 255), 'account_ids' => $ids, 'budget_minor' => $budget];
        }
        if ($clean === []) {
            throw ValidationException::withMessages(['rows' => 'Add at least one category.']);
        }

        return $clean;
    }

    /**
     * @param  list<array{category: string, account_ids: list<string>, budget_minor: int}>  $rows
     */
    private function write(DonorLayout $layout, array $rows): void
    {
        foreach ($rows as $position => $row) {
            $layout->rows()->create($row + ['position' => $position + 1]);
        }
    }
}
