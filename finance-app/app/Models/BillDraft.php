<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A supplier bill waiting for approval (App\Finance\BillApprovals). Not in
 * the books, payables, ageing or budgets, and not payable, until it is
 * approved and recorded as a Bill.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property string $status
 * @property string $supplier_id
 * @property CarbonImmutable $bill_date
 * @property CarbonImmutable|null $due_on
 * @property string|null $supplier_reference
 * @property string|null $memo
 * @property string|null $currency
 * @property string|null $exchange_rate
 * @property list<array{account_id: string, description: string, amount_minor: int, tax_code_id: string|null, cost_centre_id?: string|null, project_id?: string|null, activity_id?: string|null, fund_id?: string|null, grant_id?: string|null}> $lines
 * @property int $tax_minor tax without a code, in the bill's currency
 * @property int $total_minor in the books' currency, tax included
 * @property int $approvals_required different approvers it needs, fixed when submitted
 * @property string $submitted_by
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $review_note
 * @property string|null $bill_id the bill recorded when approved
 * @property string|null $corrects_id the returned draft this one corrects
 * @property CarbonImmutable $created_at
 * @property-read Supplier $supplier
 * @property-read User $submitter
 * @property-read User|null $reviewer
 * @property-read Bill|null $bill
 * @property-read BillDraft|null $corrects
 * @property-read Collection<int, ApprovalStep> $approvalSteps
 */
class BillDraft extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Taken back by the person who entered it. */
    public const WITHDRAWN = 'withdrawn';

    /** Sent back to whoever entered it to correct: they enter it again (corrects_id). */
    public const RETURNED = 'returned';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'bill_date' => 'immutable_date',
            'due_on' => 'immutable_date',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'lines' => 'array',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'approvals_required' => 'integer',
            'exchange_rate' => 'decimal:10',
        ];
    }

    /**
     * Its approval decisions, oldest first (App\Finance\ApprovalLevels).
     *
     * @return HasMany<ApprovalStep, $this>
     */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(ApprovalStep::class, 'subject_id')->where('subject_type', 'bill_draft')->orderBy('created_at');
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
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
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return BelongsTo<Bill, $this>
     */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /**
     * @return BelongsTo<BillDraft, $this>
     */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(BillDraft::class, 'corrects_id');
    }
}
