<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A scheduled run that raises payment requests for the bills due (App\Finance\PaymentRuns).
 *
 * @property string $id
 * @property string $number
 * @property string $name
 * @property CarbonImmutable $run_on the day the requests are raised, and their payment date
 * @property CarbonImmutable $due_by bills due on or before this day are included
 * @property string $account_id the bank or cash account they are paid from
 * @property string $status scheduled, raised or cancelled
 * @property string $created_by
 * @property CarbonImmutable|null $raised_at
 * @property array{requests: list<array{number: string, supplier: string, amountMinor: int}>, skipped: list<array{supplier: string, reason: string}>}|null $result
 * @property-read Account $account
 * @property-read User $creator
 */
class PaymentRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const SCHEDULED = 'scheduled';

    public const RAISED = 'raised';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'run_on' => 'immutable_date',
            'due_by' => 'immutable_date',
            'raised_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'result' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
