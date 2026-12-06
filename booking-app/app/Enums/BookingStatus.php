<?php

namespace App\Enums;

/**
 * The booking lifecycle. Only the transitions in allowed() exist; every
 * status change goes through BookingService, which checks them.
 */
enum BookingStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * @return list<self>
     */
    public function allowed(): array
    {
        return match ($this) {
            self::Pending => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Cancelled, self::Completed],
            default => [],
        };
    }

    public function canBecome(self $to): bool
    {
        return in_array($to, $this->allowed(), true);
    }

    /** Holds the hall (counted by the exclusion constraint). */
    public function holdsHall(): bool
    {
        return $this === self::Approved || $this === self::Completed;
    }

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Approved;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
