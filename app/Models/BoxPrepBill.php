<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A billed box-prep request, by its idempotency key (POST /admin/box-prep/bill). */
class BoxPrepBill extends Model
{
    protected $fillable = ['idempotency_key', 'customer_id', 'order_id', 'response', 'created_by'];

    protected $casts = ['response' => 'array'];
}
