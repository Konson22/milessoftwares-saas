<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * An accounting for a staff advance (expenses and cash returned) or a
 * write-off, posted once someone else approves it (App\Finance\Advances).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $staff_advance_id
 * @property string $kind
 * @property string $status
 * @property CarbonImmutable $settled_on
 * @property list<array{account_id: string, debit_minor: int, credit_minor: int, description: string|null, cost_centre_id: string|null, project_id: string|null, activity_id: string|null, fund_id: string|null, grant_id: string|null}>|null $lines
 * @property int $expenses_minor
 * @property int $refund_minor
 * @property string|null $refund_account_id
 * @property int $total_minor
 * @property string|null $note
 * @property string $submitted_by
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property string|null $budget_override
 * @property string|null $journal_id
 * @property string|null $payroll_run_id
 * @property CarbonImmutable $created_at
 * @property-read StaffAdvance $advance
 * @property-read Account|null $refundAccount
 * @property-read User $submitter
 * @property-read User|null $decider
 */
class AdvanceSettlement extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const EXPENSES = 'expenses';

    public const WRITE_OFF = 'write_off';

    /** Recovered from pay: made when a payroll run is approved, undone when it is reversed. */
    public const PAYROLL = 'payroll';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REVERSED = 'reversed';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'expenses_minor' => 'integer',
            'refund_minor' => 'integer',
            'total_minor' => 'integer',
            'settled_on' => 'immutable_date',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<StaffAdvance, $this>
     */
    public function advance(): BelongsTo
    {
        return $this->belongsTo(StaffAdvance::class, 'staff_advance_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function refundAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'refund_account_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
