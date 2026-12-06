<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of document the organization asks suppliers for (ADR-0041 D8).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $name_key
 * @property string|null $description
 * @property bool $required
 * @property bool $expires has an expiry date
 * @property string|null $category_id required only of suppliers in this category
 * @property bool $active
 * @property int $sort
 */
class SupplierDocumentType extends Model
{
    use TenantModel;

    protected $table = 'supplier_document_types';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'expires' => 'boolean', 'active' => 'boolean'];
    }
}
