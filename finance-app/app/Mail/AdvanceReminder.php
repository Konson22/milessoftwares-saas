<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** Asks a member of staff to account for an advance that is past its date. */
class AdvanceReminder extends Mailable
{
    public function __construct(
        public readonly string $staffName,
        public readonly string $number,
        public readonly string $outstanding,
        public readonly string $dueOn,
        public readonly string $organization,
    ) {}

    public function build(): static
    {
        return $this->subject("Advance {$this->number} is overdue")->html(
            '<p>'.e("Dear {$this->staffName},").'</p><p>'
            .e("Advance {$this->number} was due to be accounted for by {$this->dueOn}. {$this->outstanding} is still outstanding. Please send your receipts and any unspent cash to Finance at {$this->organization}. No new advance can be paid until this one is settled.")
            .'</p>'
        );
    }
}
