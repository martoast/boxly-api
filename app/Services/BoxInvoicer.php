<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderBox;
use Laravel\Cashier\Cashier;

/**
 * THE ONE WAY A CONSOLIDATED ORDER IS BILLED (2026-12-08). Used by POST /admin/orders/{order}/consolidate and by
 * POST /admin/box-prep/bill, so the two can never bill differently. The order of things matters:
 *   entries()     the boxes priced from Stripe (no writes)
 *   applyBoxes()  the order's boxes and fields written (inside the caller's DB transaction)
 *   sendInvoice() the Stripe invoice created, finalized and SENT — last, so a failure before it leaves nothing billed
 * voidUnpaid() takes back an unpaid invoice (void when open, delete when a draft).
 */
class BoxInvoicer
{
    /** The Stripe client (a test binds 'boxly.stripe'). */
    public static function stripe()
    {
        return app()->bound('boxly.stripe') ? app('boxly.stripe') : Cashier::stripe();
    }

    /**
     * The boxes, priced. Each input: {stripe_price_id, quantity?, price?, length?, width?, height?, weight?}.
     * Returns ['entries' => [...], 'total' => float, 'currency' => 'mxn'].
     * @throws \InvalidArgumentException naming the bad price id
     */
    public function entries(array $boxes, $stripe): array
    {
        $entries = [];
        $total = 0;
        $currency = 'mxn';
        foreach ($boxes as $boxInput) {
            try {
                $stripePrice = $stripe->prices->retrieve($boxInput['stripe_price_id'], ['expand' => ['product']]);
            } catch (\Exception $e) {
                throw new \InvalidArgumentException("Invalid Stripe Price ID: {$boxInput['stripe_price_id']}");
            }
            $quantity = $boxInput['quantity'] ?? 1;
            // a manual per-box override (a reduced-size box) falls back to the Stripe product's list price
            $boxPrice = isset($boxInput['price']) ? (float) $boxInput['price'] : $stripePrice->unit_amount / 100;
            $currency = strtolower($stripePrice->currency);
            $entries[] = [
                'stripe_price_id' => $stripePrice->id,
                'stripe_product_id' => $stripePrice->product->id,
                // the product's `type` metadata; a box product without one (Reduced Medium, 2026-12-15: "box_size cannot be null", box 3
                // of plan #17 not billed) is named by its product name, "Reduced Medium" → reduced-medium — never empty
                'box_size' => self::boxSize($stripePrice->product),
                'box_name' => $stripePrice->product->name,
                'box_price' => $boxPrice,
                'currency' => $currency,
                'quantity' => $quantity,
                'length' => $boxInput['length'] ?? null,
                'width' => $boxInput['width'] ?? null,
                'height' => $boxInput['height'] ?? null,
                'weight' => $boxInput['weight'] ?? null,
            ];
            $total += $boxPrice * $quantity;
        }

        return ['entries' => $entries, 'total' => $total, 'currency' => $currency];
    }

    /** The order's boxes replaced and its consolidation fields set (status awaiting_payment). No Stripe, no email. */
    public function applyBoxes(Order $order, array $priced, string $shipDate): void
    {
        $photos = app(BoxPhotos::class);
        $before = $photos->boxesLocked($order);
        $order->boxes()->delete();
        foreach ($priced['entries'] as $entry) {
            OrderBox::create(['order_id' => $order->id] + $entry);
        }
        $photos->rearrange($order, $before, 'rebilled'); // the photos of each box stay with it
        $entries = $priced['entries'];
        $primary = $entries[0];
        $single = count($entries) === 1;
        $order->box_price = $priced['total'];
        $order->protection_total = 0;
        $order->currency = $priced['currency'];
        $order->box_size = $single ? $primary['box_size'] : null;
        $order->stripe_price_id = $single ? $primary['stripe_price_id'] : null;
        $order->stripe_product_id = $single ? $primary['stripe_product_id'] : null;
        $order->stripe_invoice_id = null;
        $order->payment_link = null;
        $order->status = Order::STATUS_AWAITING_PAYMENT;
        $order->planned_ship_date = $shipDate;
        $order->skipEmailNotifications = true;
        $order->save();
    }

    /**
     * The Stripe invoice for the order's boxes: created, finalized and sent (Stripe emails it). Returns [invoice_id, hosted_url,
     * amount_due] — amount_due as STRIPE has it (major units), so a caller can check it against what it meant to bill.
     * $idempotencyKey makes a retried request CONTINUE Stripe's first invoice instead of creating a second (2026-12-09, Neon): the
     * create is replayed by Stripe, then the invoice's LIVE state decides — draft: lines + finalize + send; open: send; paid: done;
     * void: this key's invoice was taken back (StaleInvoiceKey: the caller moves to a fresh key).
     * Failures: a DEFINITIVE Stripe error (4xx) voids the half-made invoice and says whether the void was confirmed (BillingFailed);
     * an UNKNOWN outcome (timeout, dropped connection, Stripe 5xx) voids nothing — Stripe may have done it — and is rethrown as is,
     * so the retry uses the SAME key and picks up where Stripe is.
     */
    public function sendInvoice(Order $order, array $priced, $stripe, ?string $idempotencyKey = null): array
    {
        $user = $order->user;
        if (! $user->stripe_id) {
            $user->createAsStripeCustomer();
        }
        $count = count($priced['entries']);
        $opts = fn (string $part) => $idempotencyKey ? ['idempotency_key' => "{$idempotencyKey}:{$part}"] : [];
        $invoice = $stripe->invoices->create([
            'customer' => $user->stripe_id,
            'currency' => $priced['currency'],
            'collection_method' => 'send_invoice',
            'days_until_due' => 3,
            'description' => $count > 1 ? "Box Payment for Order {$order->order_number} - {$count} boxes" : "Box Payment for Order {$order->order_number}",
            'metadata' => [
                'type' => 'box_payment',
                'order_type' => $order->order_type ?? 'shipping',
                'order_id' => (string) $order->id,
                'order_number' => $order->order_number,
                'box_count' => (string) $count,
                'total_box_price' => (string) $priced['total'],
                'idempotency_key' => (string) $idempotencyKey,
            ],
            'auto_advance' => false,
        ], $opts('invoice'));
        // a replayed create answers with the FIRST response (a draft then): read where the invoice really is now
        $status = $idempotencyKey ? ($stripe->invoices->retrieve($invoice->id)->status ?? 'draft') : 'draft';
        if ($status === 'void' || $status === 'uncollectible') throw new StaleInvoiceKey($invoice->id);
        if ($status === 'paid') {
            $live = $stripe->invoices->retrieve($invoice->id);
            return [$invoice->id, $live->hosted_invoice_url ?? null, isset($live->amount_due) ? $live->amount_due / 100 : null];
        }
        try {
            if ($status === 'draft') {
                foreach ($priced['entries'] as $i => $entry) {
                    $line = round($entry['box_price'] * $entry['quantity'], 2);
                    $stripe->invoiceItems->create([
                        'customer' => $user->stripe_id,
                        'invoice' => $invoice->id,
                        'amount' => intval($line * 100),
                        'currency' => $priced['currency'],
                        'description' => $entry['quantity'] > 1 ? "{$entry['quantity']}x {$entry['box_name']} @ \${$entry['box_price']} each" : "{$entry['box_name']} (\${$entry['box_price']})",
                    ], $opts("item{$i}"));
                }
                $stripe->invoices->finalizeInvoice($invoice->id);
            }
            $sent = $stripe->invoices->sendInvoice($invoice->id);
        } catch (\Throwable $e) {
            if (! self::definitive($e)) throw $e; // unknown: leave it, the same key continues it
            $voided = false;
            try { $this->voidUnpaid($invoice->id, $stripe); $voided = true; } catch (\Throwable $ignored) {}
            throw new BillingFailed($e, $voided);
        }

        return [$invoice->id, $sent->hosted_invoice_url, isset($sent->amount_due) ? $sent->amount_due / 100 : null];
    }

    /** Stripe refused the request for good (4xx, not a rate limit or an idempotency clash): retrying it unchanged cannot help. */
    public static function definitive(\Throwable $e): bool
    {
        if (! $e instanceof \Stripe\Exception\ApiErrorException || $e instanceof \Stripe\Exception\ApiConnectionException) return false;
        $s = (int) $e->getHttpStatus();
        return $s >= 400 && $s < 500 && ! in_array($s, [409, 429], true);
    }

    /**
     * Take back an unpaid invoice: void when open, delete when a draft, nothing when already void. Returns the id handled.
     * @throws \RuntimeException('invoice_paid') when Stripe says it is paid
     */
    public function voidUnpaid(string $invoiceId, $stripe): string
    {
        $invoice = $stripe->invoices->retrieve($invoiceId);
        if ($invoice->status === 'paid') {
            throw new \RuntimeException('invoice_paid');
        }
        if ($invoice->status === 'open') {
            $stripe->invoices->voidInvoice($invoice->id);
        } elseif ($invoice->status === 'draft') {
            $stripe->invoices->delete($invoice->id);
        }

        return $invoice->id;
    }

    /** A box product's size key: its Stripe `type` metadata, else its name as a slug without "Box" ("Reduced Medium" → reduced-medium). */
    public static function boxSize($product): string
    {
        $type = trim((string) ($product->metadata->type ?? ''));
        if ($type !== '') return $type;
        $slug = \Illuminate\Support\Str::slug(preg_replace('/\s*\bbox\b\s*/i', ' ', (string) ($product->name ?? '')));

        return $slug !== '' ? $slug : 'box';
    }
}
