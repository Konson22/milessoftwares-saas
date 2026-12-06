<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $hall_id
 * @property string $path
 * @property string|null $caption
 */
class HallPhoto extends Model
{
    protected $fillable = ['path', 'caption', 'sort_order'];
}
