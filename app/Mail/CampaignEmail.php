<?php

namespace App\Mail;

use App\Models\EmailCampaign;
use App\Models\CampaignRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Queue\SerializesModels;

class CampaignEmail extends Mailable
{
    use Queueable, SerializesModels;

    public EmailCampaign $campaign;
    public CampaignRecipient $recipient;

    public function __construct(EmailCampaign $campaign, CampaignRecipient $recipient)
    {
        $this->campaign = $campaign;
        $this->recipient = $recipient;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address('contact@boxly.mx', 'Boxly'),
            replyTo: [
                new Address('contact@boxly.mx', 'Boxly Support'),
            ],
            subject: $this->campaign->subject,
            metadata: [
                'campaign_id' => (string) $this->campaign->id,
                'recipient_id' => (string) $this->recipient->id,
            ],
            tags: ['campaign', 'campaign-' . $this->campaign->id],
        );
    }

    private function unsubscribeUrl(): string
    {
        return config('app.url') . "/campaign/unsubscribe/{$this->recipient->tracking_token}";
    }

    /** The mail app's own "unsubscribe" button, instead of "spam". */
    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => "<{$this->unsubscribeUrl()}>", 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
    }

    public function content(): Content
    {
        $appUrl = config('app.url');

        return new Content(
            view: 'emails.campaign',
            with: [
                'body' => $this->campaign->body,
                'linkUrl' => $this->campaign->link_url
                    ? "{$appUrl}/campaign/click/{$this->recipient->tracking_token}"
                    : null,
                'linkText' => $this->campaign->link_text ?? 'Learn More',
                'unsubscribeUrl' => $this->unsubscribeUrl(),
                'pixelUrl' => "{$appUrl}/campaign/pixel/{$this->recipient->tracking_token}",
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
