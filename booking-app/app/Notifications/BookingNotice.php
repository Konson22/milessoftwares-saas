<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * The in-app notice (notification center). Written synchronously, after
 * the booking transaction has committed (Notifier), so it is never
 * duplicated by a queue retry, and stamped with the workspace it belongs
 * to (WorkspaceDatabaseChannel).
 */
class BookingNotice extends Notification
{
    use Queueable;

    /**
     * @param  array{event: string, title: string, message: string, booking_id: int|null, reference: string|null, url: string|null}  $payload
     */
    public function __construct(public readonly array $payload) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [WorkspaceDatabaseChannel::class];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }

    public function databaseType(object $notifiable): string
    {
        return $this->payload['event'];
    }
}
