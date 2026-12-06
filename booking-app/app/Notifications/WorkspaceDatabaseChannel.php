<?php

namespace App\Notifications;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The database channel, with the workspace the notice belongs to: a person
 * who uses Booking in two workspaces sees each one's notices only there.
 */
class WorkspaceDatabaseChannel extends DatabaseChannel
{
    /**
     * @return array<string, mixed>
     */
    protected function buildPayload($notifiable, Notification $notification)
    {
        return parent::buildPayload($notifiable, $notification) + [
            'organization_id' => app(CurrentTenant::class)->require()->id,
        ];
    }
}
