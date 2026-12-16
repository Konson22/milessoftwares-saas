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
 * A manual journal waiting for a second person's approval
 * (App\Finance\JournalApprovals). Not in the ledger until approved.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $number
 * @property CarbonImmutable $entry_date
 * @property string $memo
 * @property list<array{account_id: string, debit_minor: int, credit_minor: int, description: string|null, cost_centre_id: string|null, project_id: string|null}> $lines
 * @property int $total_minor
 * @property int $approvals_required different approvers it needs, fixed when submitted
 * @property string|null $corrects_id the returned draft this one corrects
 * @property-read JournalDraft|null $corrects
 * @property-read Collection<int, ApprovalStep> $approvalSteps
 * @property string $status
 * @property string $submitted_by
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $review_note
 * @property string|null $journal_id the journal posted when approved
 * @property array<string, mixed>|null $policy the approval rules in force when it was submitted (PaymentPolicy::snapshot)
 * @property CarbonImmutable $created_at
 * @property-read User $submitter
 * @property-read User|null $reviewer
 * @property-read Journal|null $journal
 */
class JournalDraft extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Taken back by the person who submitted it. */
    public const WITHDRAWN = 'withdrawn';

    /** Sent back to its preparer to correct: they enter it again (corrects_id), it is never edited. */
    public const RETURNED = 'returned';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'immutable_date',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'lines' => 'array',
            'policy' => 'array',
            'total_minor' => 'integer',
            'approvals_required' => 'integer',
        ];
    }

    /**
     * Its approval decisions, oldest first (App\Finance\ApprovalLevels).
     *
     * @return HasMany<ApprovalStep, $this>
     */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(ApprovalStep::class, 'subject_id')->where('subject_type', 'journal_draft')->orderBy('created_at');
    }

    /**
     * @return BelongsTo<JournalDraft, $this>
     */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(JournalDraft::class, 'corrects_id');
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
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }
}
