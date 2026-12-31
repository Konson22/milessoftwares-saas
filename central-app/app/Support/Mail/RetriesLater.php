<?php

namespace App\Support\Mail;

/**
 * For queued notifications: a mail server's temporary refusal (451 rate
 * limit, greylisting) is retried with growing waits instead of burning all
 * tries within seconds, as a bare `--tries=3` worker does.
 */
trait RetriesLater
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];
}
