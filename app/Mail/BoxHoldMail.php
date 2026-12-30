<?php

namespace App\Mail;

use App\Models\OrderBoxHold;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "Revisar: puede que no se pueda enviar": one mail per hold to the team. No photo attached, the link shows it. Not queued: the command has to know that it left. */
class BoxHoldMail extends Mailable
{
    use Queueable;

    public function __construct(public OrderBoxHold $hold) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), config('mail.from.name')),
            subject: "Revisar: puede que no se pueda enviar (orden {$this->hold->order_number}, {$this->hold->customer_name})",
        );
    }

    public function content(): Content
    {
        $h = $this->hold;
        $name = $h->box_label;

        return new Content(view: 'emails.box-hold', with: ['locale' => 'es', 'rows' => array_filter([
            'Orden'   => $h->order_number,
            'Cliente' => $h->customer_name,
            'Caja'    => $h->box_number ? "Caja {$h->box_number}" . ($name ? ", {$name}" : '') : ($h->wasBoxWords() ? "Sin caja asignada (estaba en {$h->wasBoxWords()})" : 'Sin caja asignada'),
            'Motivo'  => OrderBoxHold::REASONS[$h->reason] ?? $h->reason,
            'Nota'    => $h->note,
            'Marcó'   => $h->created_by_name,
        ]), 'url' => rtrim(config('app.frontend_url'), '/') . "/app/admin/orders/{$h->order_id}#fotos"]);
    }
}
