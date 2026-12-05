<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * One line of a quotation or invoice. Quantity in thousandths (3 decimals:
 * litres or units), price and amount in the document's currency.
 *
 * @property string $id
 * @property string $billing_document_id
 * @property int $position
 * @property string $description
 * @property string|null $unit
 * @property int $quantity_milli
 * @property int $unit_price_minor
 * @property int $amount_minor
 */
class BillingDocumentLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity_milli' => 'integer',
            'unit_price_minor' => 'integer',
            'amount_minor' => 'integer',
        ];
    }
}
