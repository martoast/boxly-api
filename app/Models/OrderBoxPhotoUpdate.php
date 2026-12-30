<?php

namespace App\Models;

use App\Models\Concerns\InBox;
use Illuminate\Database\Eloquent\Model;

/** The customer was sent the photo of this box (Suite's WhatsApp). One per box. */
class OrderBoxPhotoUpdate extends Model
{
    use InBox { ofOrder as private inOrder; }

    protected $guarded = ['id'];

    protected $casts = ['order_id' => 'integer', 'customer_id' => 'integer', 'box_number' => 'integer', 'photo_id' => 'integer', 'was_box' => 'array', 'sent_at' => 'datetime'];

    /** It moves with the box, but it stays about the person who was told. */
    public function ofOrder(Order $order): static
    {
        [$id, $name] = [$this->customer_id, $this->customer_name];
        $this->inOrder($order);
        if ($id) [$this->customer_id, $this->customer_name] = [$id, $name];

        return $this;
    }
}
