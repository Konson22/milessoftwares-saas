<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The email copy of an important Procurement notification: its title, its
 * short text and a link. Never prices or bid contents: the link opens
 * Procurement, which checks access again.
 */
class ProcurementNotice extends Mailable
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $heading, public ?string $text, public string $link, public string $workspace) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->heading} · {$this->workspace}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.notice', text: 'mail.notice-text');
    }
}
