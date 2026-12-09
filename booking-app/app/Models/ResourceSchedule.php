<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Opening hours for one weekday, in the workspace time zone.
 *
 * @property int $id
 * @property int $resource_id
 * @property int $weekday
 * @property string $opens_at
 * @property string $closes_at
 */
class ResourceSchedule extends Model
{
    public $timestamps = false;

    protected $fillable = ['weekday', 'opens_at', 'closes_at'];

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }

    public function opens(): string
    {
        return substr($this->opens_at, 0, 5);
    }

    public function closes(): string
    {
        return substr($this->closes_at, 0, 5);
    }
}
