<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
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
     * Why one expense line breaks a rule that can be judged on the line alone: dated outside the grant
     * period, an account the donor does not fund, or above the single-line ceiling.
     *
     * @param  iterable<GrantEligibilityRule>  $rules
     * @return list<string>
     */
    public function breaches(Grant $grant, Account $account, int $debitMinor, CarbonImmutable $date, iterable $rules): array
    {
        $reasons = [];
        if (($grant->starts_on !== null && $date->lt($grant->starts_on)) || ($grant->ends_on !== null && $date->gt($grant->ends_on))) {
            $reasons[] = 'Dated outside the grant period';
        }
        foreach ($rules as $rule) {
            $reason = match ($rule->kind) {
                GrantEligibilityRule::ACCOUNT => $account->id === $rule->account_id ? 'The donor does not fund '.$account->code.' '.$account->name : null,
                GrantEligibilityRule::MAX_LINE => $debitMinor > (int) $rule->amount_minor ? 'Above the single-line ceiling of '.Money::toMajor((int) $rule->amount_minor) : null,
                default => null,
            };
            if ($reason !== null) {
                $reasons[] = $reason.($rule->note ? " ({$rule->note})" : '');
            }
        }

        return $reasons;
    }

    /**
     * Refuses a hand-made expense line charged to a grant that blocks ineligible spending (called by
     * Ledger::check for entries made by hand). The "document needed" rule cannot be judged before the
     * entry exists and stays a report flag.
     *
     * @throws ValidationException
     */
    public function enforce(Grant $grant, Account $account, int $debitMinor, CarbonImmutable $date, string $field): void
    {
        $reasons = $this->breaches($grant, $account, $debitMinor, $date, GrantEligibilityRule::query()->where('grant_id', $grant->id)->get());
        if ($reasons !== []) {
            throw ValidationException::withMessages([$field => "Grant {$grant->dimension->code} does not allow this: ".implode('; ', $reasons).'.']);
        }
    }

    public function setBlocking(Grant $grant, bool $block, User $by): void
    {
        if ($grant->block_ineligible === $block) {
            return;
        }
        $grant->forceFill(['block_ineligible' => $block])->save();
        $this->audit->record('grant_eligibility.blocking_'.($block ? 'on' : 'off'), $grant, ['block_ineligible' => ! $block], ['block_ineligible' => $block], $by);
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
            $date = $line->journal->entry_date;
            $reasons = $this->breaches($grant, $line->account, $line->debit_minor, $date, $rules);
            foreach ($rules->where('kind', GrantEligibilityRule::DOCUMENT_OVER) as $rule) {
                if ($line->debit_minor > (int) $rule->amount_minor && isset($unsupported[$line->journal_id])) {
                    $reasons[] = 'Needs a document above '.Money::toMajor((int) $rule->amount_minor).($rule->note ? " ({$rule->note})" : '');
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
