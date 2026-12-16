<?php

namespace App\Finance;

use App\Models\DimensionValue;
use App\Models\Journal;
use App\Models\JournalLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Debit and credit totals per account, straight from the posted lines.
 *
 * Totals can be limited to lines of one value per dimension
 * ($dimensions: kind => value id, or NONE for lines without one).
 */
class Balances
{
    /** Lines with no value for the dimension. */
    public const NONE = 'none';

    /**
     * @param  bool  $withClosing  false leaves out year-end closing journals (and their reopening), for profit and loss
     * @param  array<string, string>  $dimensions  kind => value id or NONE
     * @return array<string, array{debits: int, credits: int}> keyed by account id
     */
    public function totals(?CarbonImmutable $from = null, ?CarbonImmutable $to = null, bool $withClosing = true, array $dimensions = []): array
    {
        $rows = $this->lines($from, $to, $withClosing, $dimensions)
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit_minor) AS debits, SUM(journal_lines.credit_minor) AS credits')
            ->toBase()
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row->account_id] = ['debits' => (int) $row->debits, 'credits' => (int) $row->credits];
        }

        return $totals;
    }

    /**
     * Totals per account split by the values of one dimension.
     *
     * @return array<string, array<string, array{debits: int, credits: int}>> account id => value id (or NONE) => totals
     */
    public function totalsBy(string $kind, CarbonImmutable $from, CarbonImmutable $to, bool $withClosing = true): array
    {
        $column = 'journal_lines.'.DimensionValue::column($kind);
        $rows = $this->lines($from, $to, $withClosing, [])
            ->groupBy('journal_lines.account_id', $column)
            ->select(['journal_lines.account_id', "{$column} as value_id"])
            ->selectRaw('SUM(journal_lines.debit_minor) AS debits, SUM(journal_lines.credit_minor) AS credits')
            ->toBase()
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row->account_id][$row->value_id === null ? self::NONE : (string) $row->value_id] = ['debits' => (int) $row->debits, 'credits' => (int) $row->credits];
        }

        return $totals;
    }

    /**
     * @param  array<string, string>  $dimensions
     * @return Builder<JournalLine>
     */
    private function lines(?CarbonImmutable $from, ?CarbonImmutable $to, bool $withClosing, array $dimensions): Builder
    {
        $query = JournalLine::query()
            ->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->when($from, fn ($query) => $query->whereDate('journals.entry_date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('journals.entry_date', '<=', $to))
            ->when(! $withClosing, fn ($query) => $query->whereNotIn('journals.source_type', [Journal::YEAR_CLOSE, Journal::YEAR_REOPEN]));

        foreach ($dimensions as $kind => $value) {
            $column = 'journal_lines.'.DimensionValue::column($kind);
            // A value counts with every value under it.
            $value === self::NONE ? $query->whereNull($column) : $query->whereIn($column, DimensionValue::withDescendants($value));
        }

        return $query;
    }
}
