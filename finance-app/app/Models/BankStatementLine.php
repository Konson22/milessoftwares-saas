<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One line of a bank statement: money in positive, money out negative,
 * matched to the ledger line it clears, or with others in a match group.
 * While adjustment approval is on, a line to enter in the books first
 * carries the proposed adjustment.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $bank_statement_id
 * @property string $account_id
 * @property int $position
 * @property CarbonImmutable $line_date
 * @property string $description
 * @property string|null $reference
 * @property int $amount_minor
 * @property string|null $journal_line_id
 * @property CarbonImmutable|null $matched_at
 * @property string|null $matched_by
 * @property string|null $bank_match_group_id
 * @property string|null $adjustment_account_id proposed: the other side of the entry
 * @property string|null $adjustment_memo
 * @property string|null $adjustment_by
 * @property CarbonImmutable|null $adjustment_at
 * @property-read BankStatement $statement
 * @property-read JournalLine|null $journalLine
 * @property-read BankMatchGroup|null $matchGroup
 * @property-read Account|null $adjustmentAccount
 * @property-read User|null $adjuster
 */
class BankStatementLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'line_date' => 'immutable_date',
            'amount_minor' => 'integer',
            'matched_at' => 'immutable_datetime',
            'adjustment_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<BankStatement, $this>
     */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    /**
     * Neither matched alone nor in a group.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnmatched(Builder $query): void
    {
        $query->whereNull('journal_line_id')->whereNull('bank_match_group_id');
    }

    public function matched(): bool
    {
        return $this->journal_line_id !== null || $this->bank_match_group_id !== null;
    }

    /**
     * @return BelongsTo<BankMatchGroup, $this>
     */
    public function matchGroup(): BelongsTo
    {
        return $this->belongsTo(BankMatchGroup::class, 'bank_match_group_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function adjustmentAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'adjustment_account_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function adjuster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjustment_by');
    }

    /**
     * @return BelongsTo<JournalLine, $this>
     */
    public function journalLine(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class);
    }
}
