<?php

namespace App\Petrol;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A phone sale that belongs to a shift already closed (or is too old to
 * post). Refused, never squeezed into the current shift; the refusal is
 * recorded against the shift it happened on.
 */
class LateSale extends ValidationException
{
    public function __construct(public readonly CarbonImmutable $occurredAt, string $message)
    {
        parent::__construct(Validator::make([], []));
        $this->validator->errors()->add('occurred_at', $message);
    }
}
