<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Queue\SerializesModels;

class PaymentReceived extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * The order instance.
     *
     * @var \App\Models\Order
     */
    public Order $order;

    /**
     * Create a new message instance.
     *
     * @param  \App\Models\Order  $order
     * @return void
     */
    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    /**
     * Get the message envelope.
     *
     * @return \Illuminate\Mail\Mailables\Envelope
     */
    public function envelope(): Envelope
    {
        $locale = $this->order->user->preferred_language ?? 'es';
        
        $subject = $locale === 'es' 
            ? '✅ Pago recibido - Orden ' . $this->order->order_number
            : '✅ Payment received - Order ' . $this->order->order_number;
        
        return new Envelope(
            from: new Address(
                config('mail.from.address', 'noreply@example.com'),
                config('mail.from.name', 'Boxly')
            ),
            replyTo: [
                new Address('contact@boxly.mx', 'Boxly Support'),
            ],
            subject: $subject,
            tags: ['payment-received', 'order-paid'],
            metadata: [
                'order_id' => (string) $this->order->id,
                'order_number' => $this->order->order_number,
                'amount_paid' => (string) $this->order->amount_paid,
            ],
        );
    }

    /**
     * Get the message content definition.
     *
     * @return \Illuminate\Mail\Mailables\Content
     */
    public function content(): Content
    {
        $isCrossingOnly = $this->order->isCrossingOnly();

        // All orders now go through consolidation payment - if status is PAID, payment was just received
        $isConsolidationPayment = $this->order->status === Order::STATUS_PAID;

        return new Content(
            view: 'emails.orders.payment-received',
            with: [
                'order' => $this->order,
                'user' => $this->order->user,
                'locale' => $this->order->user->preferred_language ?? 'es',
                'amountPaid' => $this->order->amount_paid,
                'currency' => strtoupper($this->order->currency ?? 'mxn'),
                'paidAt' => $this->order->paid_at ?? now(),
                'stripeInvoiceId' => $this->order->stripe_invoice_id,
                'deliveryAddress' => $this->formatDeliveryAddress(),
                'itemCount' => $this->order->items()->count(),
                'protectionTotal' => $this->order->calculateProtectionTotal(),
                'protectedBoxCount' => (int) $this->order->boxes->where('has_protection', true)->sum('quantity'),
                'totalWeight' => $this->order->actual_weight ?? $this->order->total_weight,
                'estimatedDelivery' => $this->getEstimatedDelivery(),
                'frontendUrl' => config('app.frontend_url'),
                'supportEmail' => 'contact@boxly.mx',
                'supportPhone' => '+52 (664) 123-4567',
                'isCrossingOnly' => $isCrossingOnly,
                'pickupLocation' => $isCrossingOnly ? $this->getPickupLocation() : null,
                'isConsolidationPayment' => $isConsolidationPayment,
            ]
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        // You could attach a payment receipt PDF here if needed
        return [];
    }

    /**
     * Get the tags that should be assigned to the message.
     *
     * @return array<int, string>
     */
    public function tags(): array
    {
        return [
            'payment-received',
            'order-paid',
            'order-' . $this->order->id,
            'user-' . $this->order->user_id,
            'amount-' . intval($this->order->amount_paid),
        ];
    }


    /**
     * Format the delivery address for display
     *
     * @return array
     */
    private function formatDeliveryAddress(): array
    {
        $address = $this->order->delivery_address ?? [];
        
        return [
            'street' => $address['street'] ?? '',
            'exterior_number' => $address['exterior_number'] ?? '',
            'interior_number' => $address['interior_number'] ?? null,
            'colonia' => $address['colonia'] ?? '',
            'municipio' => $address['municipio'] ?? '',
            'estado' => $address['estado'] ?? '',
            'postal_code' => $address['postal_code'] ?? '',
            'referencias' => $address['referencias'] ?? null,
            'full_address' => $this->buildFullAddress($address),
        ];
    }

    /**
     * Build full address string
     *
     * @param array $address
     * @return string
     */
    private function buildFullAddress(array $address): string
    {
        // The written address is the one on the label; the separate fields can be older.
        if (!empty($address['full_address'])) {
            return $address['full_address'];
        }

        $parts = [];
        
        if (!empty($address['street']) && !empty($address['exterior_number'])) {
            $street = $address['street'] . ' ' . $address['exterior_number'];
            if (!empty($address['interior_number'])) {
                $street .= ' Int. ' . $address['interior_number'];
            }
            $parts[] = $street;
        }
        
        if (!empty($address['colonia'])) {
            $parts[] = $address['colonia'];
        }
        
        if (!empty($address['municipio']) && !empty($address['estado'])) {
            $parts[] = $address['municipio'] . ', ' . $address['estado'];
        }
        
        if (!empty($address['postal_code'])) {
            $parts[] = 'C.P. ' . $address['postal_code'];
        }
        
        return implode(', ', $parts);
    }

    /**
     * Get estimated delivery information
     *
     * @return array
     */
    private function getEstimatedDelivery(): array
    {
        $locale = $this->order->user->preferred_language ?? 'es';
        
        // Calculate estimated delivery (3-7 business days from now)
        $minDays = 3;
        $maxDays = 7;
        
        $minDate = now()->addWeekdays($minDays);
        $maxDate = now()->addWeekdays($maxDays);
        
        return [
            'min_date' => $minDate,
            'max_date' => $maxDate,
            'range_text' => $locale === 'es' 
                ? $minDays . '-' . $maxDays . ' días hábiles'
                : $minDays . '-' . $maxDays . ' business days',
            'formatted_range' => $locale === 'es'
                ? $minDate->format('d/m') . ' - ' . $maxDate->format('d/m/Y')
                : $minDate->format('m/d') . ' - ' . $maxDate->format('m/d/Y'),
        ];
    }

    /**
     * Determine if the message should be sent.
     *
     * @return bool
     */
    public function shouldSend(): bool
    {
        // In the new flow, PAID = payment received, ready to ship
        // DELIVERED is the final status
        return $this->order->status === Order::STATUS_PAID &&
               !empty($this->order->amount_paid) &&
               $this->order->amount_paid > 0;
    }

    /**
     * Get pickup location for crossing orders
     *
     * @return array
     */
    private function getPickupLocation(): array
    {
        $locale = $this->order->user->preferred_language ?? 'es';

        return [
            'name' => 'Colectivo Las Ferias La Cacho',
            'address' => 'Tijuana, Baja California',
            'phone' => '+1 619 559-1920',
            'hours' => $locale === 'es'
                ? 'Lunes a Viernes: 9:00 AM - 6:00 PM'
                : 'Monday to Friday: 9:00 AM - 6:00 PM',
            'mapsLink' => 'https://maps.app.goo.gl/4SsEVjy2D4noFM9n8',
        ];
    }
}