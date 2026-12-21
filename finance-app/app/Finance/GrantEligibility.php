<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Grant;
use App\Models\GrantEligibilityRule;
use App\Models\JournalLine;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Donor eligibility rules (RFQ 5.3.12): what a grant may be spent on, checked against the
 * expense lines charged to it. A review for the preparer and the donor report, not a block:
 * the donor decides what is ineligible. Always checked: spending dated outside the grant's period.
 */
class GrantEligibility
{
    public function __construct(private readonly Audit $audit, private readonly UnsupportedSpending $unsupported) {}

    public function add(Grant $grant, string $kind, ?string $accountId, ?int $amountMinor, ?string $note, User $by): GrantEligibilityRule
    {
        if (! in_array($kind, GrantEligibilityRule::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Choose a rule.']);
        }
        if ($kind === GrantEligibilityRule::ACCOUNT && $accountId === null) {
            throw ValidationException::withMessages(['account_id' => 'Choose the account the donor does not fund.']);
        }
        if ($kind !== GrantEligibilityRule::ACCOUNT && ($amountMinor === null || $amountMinor <= 0)) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
        }

        $rule = GrantEligibilityRule::query()->create([
            'grant_id' => $grant->id,
            'kind' => $kind,
            'account_id' => $kind === GrantEligibilityRule::ACCOUNT ? $accountId : null,
            'amount_minor' => $kind === GrantEligibilityRule::ACCOUNT ? null : $amountMinor,
            'note' => $note === '' ? null : $note,
            'created_by' => $by->id,
        ]);
        $this->audit->record('grant_eligibility.added', $rule, null, ['grant' => $grant->id, 'kind' => $kind, 'account' => $rule->account_id, 'amountMinor' => $rule->amount_minor], $by);

        return $rule;
    }

    public function remove(GrantEligibilityRule $rule, User $by): void
    {
        $this->audit->record('grant_eligibility.removed', $rule, ['grant' => $rule->grant_id, 'kind' => $rule->kind, 'account' => $rule->account_id, 'amountMinor' => $rule->amount_minor], null, $by);
        $rule->delete();
    }

    /**
     * Expense lines charged to the grant that break a rule.
     *
     * @return list<array{journalId: string, number: string, date: string, account: string, memo: string|null, amountMinor: int, reasons: list<string>}>
     */
    public function review(Grant $grant, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rules = GrantEligibilityRule::query()->where('grant_id', $grant->id)->get();
        $unsupported = array_column($this->unsupported->forGrant($grant->dimension_value_id, $from, $to), null, 'journalId');
        $lines = JournalLine::query()
            ->where('grant_id', $grant->dimension_value_id)->where('debit_minor', '>', 0)
            ->whereHas('account', fn ($query) => $query->where('type', AccountType::Expense))
            ->whereHas('journal', fn ($query) => $query->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to))
            ->with(['journal', 'account'])->get();

        $found = [];
        foreach ($lines as $line) {
            $reasons = [];
            $date = $line->journal->entry_date;
            if (($grant->starts_on !== null && $date->lt($grant->starts_on)) || ($grant->ends_on !== null && $date->gt($grant->ends_on))) {
                $reasons[] = 'Dated outside the grant period';
            }
            foreach ($rules as $rule) {
                $reason = match ($rule->kind) {
                    GrantEligibilityRule::ACCOUNT => $line->account_id === $rule->account_id ? 'The donor does not fund '.$line->account->code.' '.$line->account->name : null,
                    GrantEligibilityRule::MAX_LINE => $line->debit_minor > (int) $rule->amount_minor ? 'Above the single-line ceiling of '.Money::toMajor((int) $rule->amount_minor) : null,
                    GrantEligibilityRule::DOCUMENT_OVER => $line->debit_minor > (int) $rule->amount_minor && isset($unsupported[$line->journal_id]) ? 'Needs a document above '.Money::toMajor((int) $rule->amount_minor) : null,
                    default => null,
                };
                if ($reason !== null) {
                    $reasons[] = $reason.($rule->note ? " ({$rule->note})" : '');
                }
            }
            if ($reasons !== []) {
                $found[] = [
                    'journalId' => $line->journal_id, 'number' => $line->journal->number, 'date' => $date->toDateString(),
                    'account' => "{$line->account->code} {$line->account->name}", 'memo' => $line->description ?? $line->journal->memo,
                    'amountMinor' => $line->debit_minor, 'reasons' => $reasons,
                ];
            }
        }
        usort($found, fn (array $a, array $b) => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);

        return $found;
    }
}
