<?php

namespace App\Exceptions;

use App\Enums\BookingStatus;
use DomainException;

/**
 * A status change the lifecycle does not allow (e.g. completing a rejected
 * booking). Rendered as a validation error (bootstrap/app.php).
 */
class InvalidTransition extends DomainException
{
    public static function between(BookingStatus $from, BookingStatus $to): self
    {
        return new self("A {$from->value} booking cannot become {$to->value}.");
    }
}
