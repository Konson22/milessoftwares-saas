<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * A logbook category (ADR-0037 A2): organises logbooks and log sheets,
 * filters them and groups template packages. Never a module of its own.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $key a starter's key; null for one made here
 * @property string $name
 * @property string|null $description
 * @property int $sort
 * @property bool $active
 */
class LogCategory extends Model
{
    use TenantModel;

    protected $table = 'log_categories';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort' => 'integer'];
    }
}
