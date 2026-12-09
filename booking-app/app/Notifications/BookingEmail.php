<?php

namespace App\Notifications;

use App\Support\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;

/**
 * The e-mail copy of a notice, sent from the queue once the transaction
 * has committed. A retried job checks the "sent" marker written by the
 * NotificationSent listener (AppServiceProvider), so a message that went
 * out is never sent twice.
 */
class BookingEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /**
     * @param  array{event: string, title: string, message: string, booking_id: int|null, reference: string|null, url: string|null, lines?: list<string>, organization?: string, footer?: string|null, ics?: string|null}  $payload
     */
    public function __construct(public readonly array $payload)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! Cache::has(self::sentKey((string) $this->id));
    }

    public static function sentKey(string $id): string
    {
        return 'notification-sent:'.$id;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = (string) ($this->payload['organization'] ?? Settings::get('organization_name'));
        $mail = (new MailMessage)
            ->subject('['.$organization.'] '.$this->payload['title'])
            ->greeting('Hello '.($notifiable->name ?? ''))
            ->line($this->payload['message']);

        foreach ($this->payload['lines'] ?? [] as $line) {
            $mail->line($line);
        }

        if ($this->payload['url']) {
            $mail->action('Open booking', $this->payload['url']);
        }

        // A calendar invite (ADR-0043): Gmail, Outlook and Apple Mail offer
        // to add it, or remove the event when the booking is cancelled.
        if (! empty($this->payload['ics'])) {
            $method = str_contains($this->payload['ics'], 'METHOD:CANCEL') ? 'CANCEL' : 'PUBLISH';
            $mail->attachData($this->payload['ics'], ($this->payload['reference'] ?? 'booking').'.ics', [
                'mime' => 'text/calendar; charset=utf-8; method='.$method,
            ]);
        }

        return $mail->salutation((string) ($this->payload['footer'] ?? Settings::get('email_footer')));
    }
}
