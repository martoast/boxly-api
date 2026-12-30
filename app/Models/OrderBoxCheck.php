<?php

namespace App\Models;

use App\Models\Concerns\InBox;
use Illuminate\Database\Eloquent\Model;

/** "Sí, es todo": a person said the photos show everything that goes in this box (see App\Services\BoxPhotos). Never deleted; undone_at when it no longer counts. */
class OrderBoxCheck extends Model
{
    use InBox;

    protected $guarded = ['id'];

    protected $casts = ['order_id' => 'integer', 'customer_id' => 'integer', 'box_number' => 'integer', 'was_box' => 'array', 'confirmed_at' => 'datetime', 'undone_at' => 'datetime', 'history' => 'array'];
}
