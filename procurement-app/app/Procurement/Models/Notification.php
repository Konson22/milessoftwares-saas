<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Something a member is told (ADR-0041 Phase 2): a title, a short text and
 * a link inside Procurement; never prices or bid contents.
 *
 * @property string $id
 * @property string $user_id
 * @property string $category approvals, sourcing or suppliers
 * @property string $event
 * @property string $title
 * @property string|null $body
 * @property string $link
 * @property string $dedupe_key
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable|null $emailed_at
 * @property CarbonImmutable $created_at
 */
class Notification extends Model
{
    use TenantModel;

    public const CATEGORIES = ['approvals', 'sourcing', 'suppliers'];

    public const CATEGORY_LABELS = [
        'approvals' => 'Approvals waiting for me, and decisions on what I submitted',
        'sourcing' => 'Sourcing: sealed bids to open, evaluations to do',
        'suppliers' => 'Supplier documents expiring or expired',
    ];

    public const UPDATED_AT = null;

    protected $table = 'procurement_notifications';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['read_at' => 'immutable_datetime', 'emailed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
