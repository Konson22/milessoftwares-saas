<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * @property int $id
 * @property string $organization_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property bool $countable
 * @property bool $is_active
 * @property-read Pivot&object{quantity: int|string} $pivot
 */
class Equipment extends Model
{
    use BelongsToTenant;

    protected $table = 'equipment';

    protected $fillable = ['name', 'code', 'description', 'countable', 'is_active'];

    protected function casts(): array
    {
        return ['countable' => 'boolean', 'is_active' => 'boolean'];
    }
}
