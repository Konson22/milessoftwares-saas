<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One donor rule on a grant's spending (App\Finance\GrantEligibility).
 *
 * @property string $id
 * @property string $grant_id
 * @property string $kind account, max_line or document_over
 * @property string|null $account_id the account the donor does not fund (kind account)
 * @property int|null $amount_minor books' currency: the ceiling (max_line) or the amount above which a document is needed (document_over)
 * @property string|null $note
 */
class GrantEligibilityRule extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ACCOUNT = 'account';

    public const MAX_LINE = 'max_line';

    public const DOCUMENT_OVER = 'document_over';

    public const KINDS = [self::ACCOUNT, self::MAX_LINE, self::DOCUMENT_OVER];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
