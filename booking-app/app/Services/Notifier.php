<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\LineApproval;
use App\Models\Booking;
use App\Models\BookingLine;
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
            $booking->loadMissing('lines.resource.managers', 'organizer');
            $recipients = $this->recipients($event, $booking)
                ->reject(fn (User $user) => $actor !== null && $user->id === $actor->id && $event !== 'submitted')
                ->filter(fn (User $user) => People::canUseBooking($user))
                ->unique('id');

            foreach ($recipients as $user) {
                $payload = $this->payload($event, $booking, $note, $lines);
                $user->notify(new BookingNotice($payload));
                if (Settings::get('email_notifications')) {
                    $user->notify(new BookingEmail($payload + ['ics' => $this->invite($event, $booking, $user)]));
                }
            }
        });
    }

    /**
     * The calendar invite for the organizer and creator (ADR-0043): added
     * when the booking is confirmed or changed while confirmed, withdrawn
     * when it is cancelled or goes back for approval. Other recipients get
     * the notice only.
     */
    private function invite(string $event, Booking $booking, User $user): ?string
    {
        if ($user->id !== $booking->organizer_id && $user->id !== $booking->created_by) {
            return null;
        }

        return match (true) {
            $event === 'approved', $event === 'modified' && $booking->status === BookingStatus::Approved => app(BookingCalendar::class)->invite($booking, $user, cancel: false),
            // Cancelled, or changed and waiting for approval again: nothing
            // is held until it is approved, which sends the invite anew.
            $event === 'cancelled', $event === 'modified' => app(BookingCalendar::class)->invite($booking, $user, cancel: true),
            default => null,
        };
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
            'cancelled', 'modified' => $owner->merge($this->approvers($booking, pendingOnly: false)),
            default => $owner,
        };
    }

    /**
     * @return Collection<int, User>
     */
    public function approvers(Booking $booking, bool $pendingOnly = true): Collection
    {
        $lines = $booking->lines->filter(fn (BookingLine $l) => ! $pendingOnly || $l->approval === LineApproval::Pending);
        $managers = $lines->flatMap(fn (BookingLine $l) => $l->resource->managers)
            ->filter(fn (User $user) => $user->hasPermission('approvals.manage') || $user->hasPermission('approvals.manage_all'))
            ->unique('id');

        // No one runs those resources: whoever approves everything is told.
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
        $sameDay = Clock::date($booking->starts_at) === Clock::date($booking->ends_at);
        $when = $sameDay
            ? Clock::date($booking->starts_at).', '.Clock::time($booking->starts_at).'–'.Clock::time($booking->ends_at)
            : Clock::dateTime($booking->starts_at).' to '.Clock::dateTime($booking->ends_at);
        $what = "“{$booking->title}” ({$booking->describeResources()}) on {$when}";

        [$title, $message] = match ($event) {
            'submitted' => ["Booking request {$booking->reference} submitted", "Your request for {$what} was received and is waiting for approval. It is not confirmed yet."],
            'approval_request' => ["Approval needed: {$booking->reference}", "{$booking->organizer->name} asked for {$what}".($booking->participants ? " ({$booking->participants} people)." : '.')],
            'approved' => ["Booking {$booking->reference} approved", "Your booking for {$what} is confirmed."],
            'rejected' => ["Booking {$booking->reference} rejected", "Your request for {$what} was rejected."],
            'modified' => ["Booking {$booking->reference} changed", "The booking {$what} was modified."],
            'cancelled' => ["Booking {$booking->reference} cancelled", "The booking {$what} was cancelled."],
            'reminder' => ["Reminder: {$booking->title}", "Your booking {$what} is coming up."],
            'closure' => ["Unavailability affects {$booking->reference}", "Something in your booking {$what} will be unavailable during it."],
            'slot_taken' => ["Slot taken: {$booking->reference}", "Another booking was approved for what you asked for {$what}. Your request stays pending but cannot be approved as it is: change the time or what you book, or cancel it."],
            'expired' => ["Request {$booking->reference} expired", "Your request for {$what} was not approved before it was due to start, so it has expired. Nothing was reserved for you."],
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
