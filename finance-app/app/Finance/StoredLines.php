<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\DimensionValue;
use Illuminate\Validation\ValidationException;

/**
 * Journal lines kept for later (recurring journals, journals waiting for
 * approval): account and dimension ids ({kind}_id) with amounts in minor
 * units, turned into ledger lines with today's accounts when they are posted.
 */
final class StoredLines
{
    /**
     * @param  list<array{account_id: string, debit_minor: int, credit_minor: int, description: string|null, cost_centre_id?: string|null, project_id?: string|null, activity_id?: string|null, fund_id?: string|null, grant_id?: string|null}>  $lines
     * @return list<array{account: Account, debit: int, credit: int, description: string|null, cost_centre: DimensionValue|null, project: DimensionValue|null, activity: DimensionValue|null, fund: DimensionValue|null, grant: DimensionValue|null}>
     *
     * @throws ValidationException when an account no longer exists
     */
    public static function toLedger(array $lines): array
    {
        $accounts = Account::query()->whereIn('id', array_column($lines, 'account_id'))->get()->keyBy('id');
        $values = DimensionValue::query()->whereIn('id', self::dimensionIds($lines))->get()->keyBy('id');

        $ledgerLines = [];
        foreach ($lines as $index => $line) {
            $account = $accounts->get($line['account_id']) ?? throw ValidationException::withMessages(["lines.{$index}.account_id" => 'An account on this journal no longer exists.']);
            $value = fn (string $column): ?DimensionValue => isset($line[$column]) ? $values->get($line[$column]) : null;
            // One per DimensionValue::KINDS.
            $ledgerLines[] = [
                'account' => $account,
                'debit' => (int) $line['debit_minor'],
                'credit' => (int) $line['credit_minor'],
                'description' => $line['description'] ?? null,
                'cost_centre' => $value('cost_centre_id'),
                'project' => $value('project_id'),
                'activity' => $value('activity_id'),
                'fund' => $value('fund_id'),
                'grant' => $value('grant_id'),
                'department' => $value('department_id'),
                'location' => $value('location_id'),
                'output' => $value('output_id'),
            ];
        }

        return $ledgerLines;
    }

    /**
     * Every dimension value id named on the lines.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<string>
     */
    public static function dimensionIds(array $lines): array
    {
        $ids = [];
        foreach (DimensionValue::KINDS as $kind) {
            $ids = [...$ids, ...array_column($lines, DimensionValue::column($kind))];
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * The lines as the lines editor starts from them (LinesEditor initial).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{accountId: string, description: string, debit: string, credit: string, dims: object}>
     */
    public static function forEditor(array $lines): array
    {
        $money = fn (int $minor) => $minor === 0 ? '' : Money::toMajor($minor);

        return array_values(array_map(fn (array $line) => [
            'accountId' => (string) $line['account_id'],
            'description' => (string) ($line['description'] ?? ''),
            'debit' => $money((int) $line['debit_minor']),
            'credit' => $money((int) $line['credit_minor']),
            // kind => value id; an object even when empty.
            'dims' => (object) array_filter(array_combine(DimensionValue::KINDS, array_map(fn (string $kind) => $line[DimensionValue::column($kind)] ?? null, DimensionValue::KINDS))),
        ], $lines));
    }

    /**
     * The total of the debits.
     *
     * @param  list<array{debit_minor: int}>  $lines
     */
    public static function total(array $lines): int
    {
        return (int) array_sum(array_column($lines, 'debit_minor'));
    }
}
