<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A quotation or an invoice to a customer. Amounts are in the document's
 * own currency.
 *
 * Quotation: draft → sent → accepted (converted to an invoice) | declined.
 * Invoice: draft → issued → partly_paid → paid; issued or draft → void.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $branch_id
 * @property string $type
 * @property string $number
 * @property string $status
 * @property string $customer_id
 * @property string $currency
 * @property CarbonImmutable $issue_date
 * @property CarbonImmutable|null $due_date
 * @property CarbonImmutable|null $valid_until
 * @property int $tax_bps
 * @property int $subtotal_minor
 * @property int $tax_minor
 * @property int $total_minor
 * @property string|null $reference
 * @property string|null $notes
 * @property string|null $quotation_id
 * @property string $created_by
 * @property string|null $issued_by
 * @property CarbonImmutable|null $issued_at
 * @property string|null $voided_by
 * @property CarbonImmutable|null $voided_at
 * @property string|null $void_reason
 */
class BillingDocument extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const QUOTATION = 'quotation';

    public const INVOICE = 'invoice';

    public const DRAFT = 'draft';

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const ISSUED = 'issued';

    public const PARTLY_PAID = 'partly_paid';

    public const PAID = 'paid';

    public const VOID = 'void';

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'issue_date' => 'immutable_date',
            'due_date' => 'immutable_date',
            'valid_until' => 'immutable_date',
            'issued_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'tax_bps' => 'integer',
            'subtotal_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
        ];
    }

    public function isQuotation(): bool
    {
        return $this->type === self::QUOTATION;
    }

    public function isInvoice(): bool
    {
        return $this->type === self::INVOICE;
    }

    /** Lines and totals may still change. */
    public function editable(): bool
    {
        return $this->status === self::DRAFT || ($this->isQuotation() && $this->status === self::SENT);
    }

    /** On the customer's balance: issued and not voided. */
    public function posted(): bool
    {
        return $this->isInvoice() && in_array($this->status, [self::ISSUED, self::PARTLY_PAID, self::PAID], true);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<BillingDocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(BillingDocumentLine::class)->orderBy('position');
    }

    /**
     * Receipts: customer payments that settle this invoice.
     *
     * @return HasMany<CreditEntry, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CreditEntry::class)->where('kind', CreditEntry::PAYMENT);
    }

    /** Paid so far, in the invoice's currency (payments are taken in it). */
    public function paidMinor(): int
    {
        return -(int) $this->payments()->sum('amount_minor');
    }

    public function balanceMinor(): int
    {
        return $this->posted() ? max(0, $this->total_minor - $this->paidMinor()) : 0;
    }
}
