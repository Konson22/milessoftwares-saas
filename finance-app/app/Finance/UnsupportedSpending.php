<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Attachment;
use App\Models\Bill;
use App\Models\JournalLine;
use App\Models\PaymentRequest;
use Carbon\CarbonImmutable;

/**
 * Spending charged to a grant with nothing to back it: expense lines whose
 * journal, bill or payment request has no supporting document attached
 * (App\Finance\Attachments). A flag for review before a donor report goes out,
 * not a verdict: the donor decides what is ineligible.
 *
 * shortcut: grants only, and "no document" is the only test; add projects and
 * the donor's own eligibility rules when an organization supplies them.
 */
class UnsupportedSpending
{
    /**
     * @return list<array{journalId: string, number: string, date: string, memo: string, account: string, amountMinor: int}>
     */
    public function forGrant(string $grantDimensionId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = JournalLine::query()
            ->where('grant_id', $grantDimensionId)
            ->where('debit_minor', '>', 0)
            ->whereHas('account', fn ($q) => $q->where('type', AccountType::Expense))
            ->whereHas('journal', fn ($q) => $q->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to))
            ->with(['journal', 'account'])
            ->get();
        if ($lines->isEmpty()) {
            return [];
        }

        $journalIds = $lines->pluck('journal_id')->unique()->all();
        $supported = $this->attachedTo('journal', $journalIds);
        foreach ([['bill', Bill::class], ['payment_request', PaymentRequest::class]] as [$type, $model]) {
            $records = $model::query()->whereIn('journal_id', $journalIds)->pluck('journal_id', 'id');
            foreach ($this->attachedTo($type, $records->keys()->all()) as $recordId => $_) {
                $supported[$records[$recordId]] = true;
            }
        }

        return $lines->reject(fn (JournalLine $line) => isset($supported[$line->journal_id]))
            ->sortBy(fn (JournalLine $line) => $line->journal->entry_date->toDateString().$line->journal->number)
            ->map(fn (JournalLine $line) => [
                'journalId' => $line->journal_id,
                'number' => $line->journal->number,
                'date' => $line->journal->entry_date->toDateString(),
                'memo' => $line->description ?? $line->journal->memo,
                'account' => "{$line->account->code} {$line->account->name}",
                'amountMinor' => $line->debit_minor,
            ])->values()->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, true> the ids that have a document
     */
    private function attachedTo(string $type, array $ids): array
    {
        return array_fill_keys(Attachment::query()->where('subject_type', $type)->whereIn('subject_id', $ids)->pluck('subject_id')->all(), true);
    }
}
