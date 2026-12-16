<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Statement lines and ledger lines of one bank account matched together
 * because their totals agree (App\Finance\Reconciliation::matchGroup).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $bank_statement_id
 * @property string $account_id
 * @property string $matched_by
 * @property CarbonImmutable $matched_at
 * @property-read Collection<int, BankStatementLine> $statementLines
 * @property-read Collection<int, JournalLine> $journalLines
 */
class BankMatchGroup extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['matched_at' => 'immutable_datetime'];
    }

    /**
     * @return HasMany<BankStatementLine, $this>
     */
    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    /**
     * The ledger lines it clears (through bank_cleared_lines).
     *
     * @return BelongsToMany<JournalLine, $this>
     */
    public function journalLines(): BelongsToMany
    {
        return $this->belongsToMany(JournalLine::class, 'bank_cleared_lines');
    }
}
