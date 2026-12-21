<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * This product's settings for one organization (one row per tenant).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $display_name
 * @property string $currency
 * @property string $timezone
 * @property bool $journal_approval manual journals need a second person's approval
 * @property int|null $journal_approval_threshold_minor only from this total up (null: all)
 * @property bool $bill_approval bills entered by hand wait for approval before they are recorded
 * @property int|null $bill_approval_threshold_minor only from this total up, books' currency (null: all)
 * @property int|null $payment_approval_threshold_minor below this, payments need no approval (null: all do)
 * @property bool $payment_review requests are reviewed before approval
 * @property list<string>|null $dimensions optional dimensions switched on (DimensionValue::OPTIONAL)
 * @property bool $budget_control spending over budget needs an override (App\Finance\BudgetControl)
 * @property bool $budget_approval budgets need someone else's approval before they count (App\Finance\BudgetApprovals)
 * @property bool $bank_adjustment_approval statement lines entered in the books need someone else's approval (App\Finance\Reconciliation)
 * @property bool $strict_segregation closes the cases the always-on separation rules leave open (RFQ 5.14.05); off for organisations that existed before, on for new ones
 * @property bool $payroll_require_allocation a payroll run is refused while anyone paid has no allocation (RFQ 5.9.10)
 * @property int|null $petty_cash_max_minor the most one petty cash voucher may be (null: none may be recorded)
 */
class Workspace extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['display_name', 'currency', 'timezone'];

    protected function casts(): array
    {
        return [
            'journal_approval' => 'boolean',
            'journal_approval_threshold_minor' => 'integer',
            'bill_approval' => 'boolean',
            'bill_approval_threshold_minor' => 'integer',
            'payment_approval_threshold_minor' => 'integer',
            'payment_review' => 'boolean',
            'petty_cash_max_minor' => 'integer',
            'budget_control' => 'boolean',
            'budget_approval' => 'boolean',
            'bank_adjustment_approval' => 'boolean',
            'dimensions' => 'array',
            'payroll_require_allocation' => 'boolean',
            'strict_segregation' => 'boolean',
        ];
    }

    /**
     * The current tenant's row (null until the platform has provisioned it).
     */
    /** Strict separation of duties is on only where the organization has switched it on. */
    public static function strictSegregation(): bool
    {
        return self::current()?->strict_segregation === true;
    }

    public static function current(): ?self
    {
        return static::query()->first();
    }
}
