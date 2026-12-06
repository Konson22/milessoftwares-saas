<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $user_id
 * @property array<string, bool>|null $email by category; missing means on
 */
class NotificationSetting extends Model
{
    use TenantModel;

    protected $table = 'procurement_notification_settings';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['email' => 'array'];
    }
}
