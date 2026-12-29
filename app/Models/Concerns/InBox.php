<?php

namespace App\Models\Concerns;

use App\Models\Order;

/** A row about one box of an order (a photo, a message told, a hold): App\Services\BoxPhotos moves them all the same way. */
trait InBox
{
    /** The order's number and customer, as they are now: they stay when the order is deleted. */
    public function ofOrder(Order $order): static
    {
        $this->order_id = $order->id;
        $this->order_number = $order->order_number;
        $this->customer_id = $order->user_id;
        $this->customer_name = $order->user?->name;

        return $this;
    }

    /** "Caja 2, Large" (", de la orden X" when that order was merged into this one). Null: it did not lose a box. */
    public function wasBoxWords(): ?string
    {
        if (! $w = $this->was_box) {
            return null;
        }
        $name = trim(preg_replace('/ [\d.]+x[\d.]+x[\d.]+$/', '', (string) $w['label']));

        return "Caja {$w['number']}" . ($name !== '' && $name !== 'Caja' ? ", {$name}" : '')
            . (! empty($w['order_number']) && $w['order_number'] !== $this->order_number ? ", de la orden {$w['order_number']}" : '');
    }
}
