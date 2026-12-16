<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Procurement's settings for one organization (one row per tenant): the
 * workspace currency, separation of duties, quotation and plan rules,
 * method limits and the Finance connection.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $display_name
 * @property string $currency
 * @property string $timezone
 * @property bool $allow_self_approval
 * @property string $late_policy strict, record_late or exception (ADR-0041 D3)
 * @property bool $require_plan
 * @property int $min_quotations
 * @property array<string, int>|null $method_limits
 * @property int $invoice_tolerance_percent
 * @property string|null $delivery_address
 * @property string|null $order_terms
 * @property bool $finance_bills_enabled
 * @property string|null $finance_expense_account
 * @property list<string>|null $committee_methods methods that need an evaluation committee (ADR-0041 D6)
 * @property list<string>|null $sealed_methods methods sealed besides RFP and tender (ADR-0041 D10)
 * @property bool $require_conflict_declaration evaluators declare conflicts of interest before scoring (ADR-0041 D6)
 * @property bool $supplier_portal suppliers sign in to the portal (ADR-0044)
 * @property bool $supplier_self_registration companies may register themselves in the portal
 * @property bool $require_qualification only qualified suppliers are invited or compete
 * @property int $qualification_months how long a qualification lasts
 * @property bool $dps_enabled dynamic supplier pools are approved for use (ADR-0044 Phase 5)
 */
class Workspace extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = [
        'display_name', 'currency', 'timezone',
        'allow_self_approval', 'require_plan', 'min_quotations', 'method_limits', 'invoice_tolerance_percent', 'late_policy',
        'committee_methods', 'require_conflict_declaration', 'sealed_methods',
        'delivery_address', 'order_terms', 'finance_bills_enabled', 'finance_expense_account',
        'supplier_portal', 'supplier_self_registration', 'require_qualification', 'qualification_months', 'dps_enabled',
    ];

    protected $attributes = [
        'allow_self_approval' => false,
        'require_plan' => false,
        'min_quotations' => 3,
        'invoice_tolerance_percent' => 0,
        'finance_bills_enabled' => false,
        'require_conflict_declaration' => false,
        'supplier_portal' => false,
        'supplier_self_registration' => false,
        'require_qualification' => false,
        'qualification_months' => 12,
        'dps_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'allow_self_approval' => 'boolean',
            'require_plan' => 'boolean',
            'min_quotations' => 'integer',
            'method_limits' => 'array',
            'invoice_tolerance_percent' => 'integer',
            'finance_bills_enabled' => 'boolean',
            'committee_methods' => 'array',
            'sealed_methods' => 'array',
            'require_conflict_declaration' => 'boolean',
            'supplier_portal' => 'boolean',
            'supplier_self_registration' => 'boolean',
            'require_qualification' => 'boolean',
            'qualification_months' => 'integer',
            'dps_enabled' => 'boolean',
        ];
    }

    /**
     * The current tenant's row (null until the platform has provisioned it).
     */
    public static function current(): ?self
    {
        return static::query()->first();
    }

    /**
     * The current tenant's settings, made with the defaults on first use.
     */
    public static function settings(): self
    {
        $organization = app(CurrentTenant::class)->require();

        return static::query()->firstOrCreate([], [
            'display_name' => $organization->displayName,
            'currency' => $organization->defaultCurrency ?? 'USD',
            'timezone' => $organization->timezone ?? 'UTC',
        ]);
    }

    /** The upper limit for a method, in workspace minor units; null for none. */
    public function methodLimit(string $method): ?int
    {
        $limit = $this->method_limits[$method] ?? null;

        return is_numeric($limit) ? (int) $limit : null;
    }
}
