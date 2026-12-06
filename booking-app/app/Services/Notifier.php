<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\User;
use App\Notifications\BookingEmail;
use App\Notifications\BookingNotice;
use App\Support\Clock;
use App\Support\People;
use App\Support\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who hears about a booking event, and how. Everything is sent only after
 * the surrounding transaction commits (a rolled-back booking notifies
 * nobody). The person who did the thing is not told about it.
 */
final class Notifier
{
    /**
     * @param  list<string>  $lines  extra lines for the e-mail
     */
    public function booking(string $event, Booking $booking, ?User $actor = null, ?string $note = null, array $lines = []): void
    {
        if (! Settings::eventEnabled($event)) {
            return;
        }

        DB::afterCommit(function () use ($event, $booking, $actor, $note, $lines) {
            $booking->loadMissing('hall', 'organizer');
            $recipients = $this->recipients($event, $booking)
                ->reject(fn (User $user) => $actor !== null && $user->id === $actor->id && $event !== 'submitted')
                ->filter(fn (User $user) => People::canUseBooking($user))
                ->unique('id');

            foreach ($recipients as $user) {
                $payload = $this->payload($event, $booking, $note, $lines);
                $user->notify(new BookingNotice($payload));
                if (Settings::get('email_notifications')) {
                    $user->notify(new BookingEmail($payload));
                }
            }
        });
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(string $event, Booking $booking): Collection
    {
        $owner = collect([$booking->organizer]);
        if ($booking->created_by !== $booking->organizer_id) {
            $owner->push(User::query()->find($booking->created_by));
        }
        $owner = $owner->filter();

        return match ($event) {
            'approval_request' => $this->approvers($booking),
            'cancelled', 'modified' => $owner->merge($this->approvers($booking)),
            default => $owner,
        };
    }

    /**
     * @return Collection<int, User>
     */
    public function approvers(Booking $booking): Collection
    {
        $managers = $booking->hall->managers()->get()
            ->filter(fn (User $user) => $user->hasPermission('approvals.manage') || $user->hasPermission('approvals.manage_all'));

        // No one runs the hall: whoever approves for every hall is told.
        if ($managers->isEmpty()) {
            $managers = People::all()
                ->filter(fn (User $user) => $user->hasPermission('approvals.manage_all'));
        }

        return $managers->values();
    }

    /**
     * @param  list<string>  $lines
     * @return array{event: string, title: string, message: string, booking_id: int|null, reference: string|null, url: string|null, lines: list<string>, organization: string, footer: mixed}
     */
    private function payload(string $event, Booking $booking, ?string $note, array $lines): array
    {
        $when = Clock::date($booking->starts_at).', '.Clock::time($booking->starts_at).'–'.Clock::time($booking->ends_at);
        $what = "“{$booking->title}” in {$booking->hall->name} on {$when}";

        [$title, $message] = match ($event) {
            'submitted' => ["Booking request {$booking->reference} submitted", "Your request for {$what} was received and is waiting for approval. It is not confirmed yet."],
            'approval_request' => ["Approval needed: {$booking->reference}", "{$booking->organizer->name} asked for {$what} ({$booking->participants} participants)."],
            'approved' => ["Booking {$booking->reference} approved", "Your booking for {$what} is confirmed."],
            'rejected' => ["Booking {$booking->reference} rejected", "Your request for {$what} was rejected."],
            'modified' => ["Booking {$booking->reference} changed", "The booking {$what} was modified."],
            'cancelled' => ["Booking {$booking->reference} cancelled", "The booking {$what} was cancelled."],
            'reminder' => ["Reminder: {$booking->title}", "Your meeting {$what} is coming up."],
            'closure' => ["Hall closure affects {$booking->reference}", "{$booking->hall->name} will be unavailable during your booking {$what}."],
            default => ["Booking {$booking->reference}", $what],
        };

        if ($note !== null && $note !== '') {
            $message .= ' Reason: '.$note;
        }

        return [
            'event' => $event,
            'title' => $title,
            'message' => $message,
            'booking_id' => $booking->id,
            'reference' => $booking->reference,
            'url' => route('bookings.show', $booking),
            'lines' => $lines,
            // E-mails are sent from the queue, outside the workspace.
            'organization' => (string) Settings::get('organization_name'),
            'footer' => Settings::get('email_footer'),
        ];
    }
}
