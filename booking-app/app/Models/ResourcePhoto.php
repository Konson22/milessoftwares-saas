<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $resource_id
 * @property string $path
 * @property string|null $caption
 */
class ResourcePhoto extends Model
{
    protected $fillable = ['path', 'caption', 'sort_order'];
}
