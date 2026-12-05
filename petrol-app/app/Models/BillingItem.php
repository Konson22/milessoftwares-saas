<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * Something sold on quotations and invoices besides fuel and services,
 * remembered from the first time it was typed. name_key is the name in
 * lower case with single spaces, so "Engine Oil" and "engine  oil" are one.
 *
 * @property string $id
 * @property string $name
 * @property string $name_key
 * @property string|null $unit
 * @property int $price_minor
 * @property string $currency
 * @property bool $active
 */
class BillingItem extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'active' => 'boolean',
        ];
    }

    public static function keyFor(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
