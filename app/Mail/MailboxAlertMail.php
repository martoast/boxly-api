<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The PO box check's alert to the team: a pickup that does not add up, or the PO box gone quiet. Built by App\Services\MailboxAlerts.
 * Not queued, unlike the other team mails: the command has to know that it left, or it tries again.
 */
class MailboxAlertMail extends Mailable
{
    use Queueable;

    /** @param array $alert {subject, lines: string[], counts: ?array<string, int|string>, receipts: string[], missing: string[], url, button} */
    public function __construct(public array $alert) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), config('mail.from.name')),
            subject: $this->alert['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.mailbox-alert', with: $this->alert + ['locale' => 'es']);
    }
}
