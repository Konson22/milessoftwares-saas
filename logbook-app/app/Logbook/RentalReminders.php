<?php

namespace App\Logbook;

use App\Logbook\Models\RentalAgreement;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Rental notices (ADR-0035 §7), sent by logbook:operations: upcoming
 * return (the agreement's days before), due today, overdue (once a day
 * until it is returned) and a reservation starting today. To the
 * agreement's responsible person and the rental managers; one per
 * agreement, kind and day (the notification dedupe key).
 */
final class RentalReminders
{
    public static function send(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $tz = Workspace::current()->timezone ?? 'UTC';
        $local = $now->setTimezone($tz);
        $day = $local->toDateString();
        $endOfDay = $local->endOfDay()->utc();
        $sent = 0;
        $managers = null;

        $agreements = RentalAgreement::query()->with('party:id,name')
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('status', 'active')->where('ends_at', '<=', $local->addDays(31)->utc()))
                ->orWhere(fn ($r) => $r->where('status', 'reserved')->where('starts_at', '<=', $endOfDay)->where('ends_at', '>', $now)))
            ->get();
        foreach ($agreements as $agreement) {
            $kind = self::kind($agreement, $now, $local);
            if ($kind === null) {
                continue;
            }
            $managers ??= array_values(array_unique([...Notifications::holders(Rentals::MANAGE), ...Notifications::holders('logbook.manage')]));
            $to = array_values(array_unique(array_filter([$agreement->responsible_id, ...$managers])));
            $title = match ($kind) {
                'upcoming' => "{$agreement->reference}: return due ".Rentals::local($agreement->ends_at),
                'due' => "{$agreement->reference}: return due today, ".$agreement->ends_at->setTimezone($tz)->format('H:i'),
                'overdue' => "{$agreement->reference}: return overdue since ".Rentals::local($agreement->ends_at),
                default => "{$agreement->reference}: hire starts today, ".$agreement->starts_at->setTimezone($tz)->format('H:i'),
            };
            foreach ($to as $userId) {
                Notifications::tell((string) $userId, [
                    'category' => 'rental', 'event' => "rental.{$kind}", 'title' => $title,
                    'body' => RentalAgreement::DIRECTIONS[$agreement->direction].' · '.$agreement->party->name,
                    'subject_type' => 'rental', 'subject_id' => $agreement->id, 'link' => "rentals/{$agreement->id}",
                    'dedupe' => "rental:{$agreement->id}:{$kind}:{$day}", 'email' => $kind === 'overdue',
                ]);
                $sent++;
            }
        }

        return $sent;
    }

    /** Which notice, if any, the agreement gets today. */
    public static function kind(RentalAgreement $agreement, CarbonImmutable $now, CarbonImmutable $local): ?string
    {
        $tz = $local->getTimezone();
        if ($agreement->status === 'reserved') {
            return $agreement->starts_at->setTimezone($tz)->toDateString() === $local->toDateString() ? 'starting' : null;
        }
        if ($agreement->status !== 'active') {
            return null;
        }
        if ($agreement->ends_at->lt($now)) {
            return 'overdue';
        }
        $endsDay = $agreement->ends_at->setTimezone($tz)->startOfDay();
        $days = (int) $local->startOfDay()->diffInDays($endsDay);
        if ($days === 0) {
            return 'due';
        }

        return $agreement->remind_days_before > 0 && $days === $agreement->remind_days_before ? 'upcoming' : null;
    }
}
