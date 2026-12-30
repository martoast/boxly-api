<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Per order: "No avisar al cliente", when its photos last changed, when its last box was finished, and the boxes it had when they were cleared. */
class OrderBoxPhotoSetting extends Model
{
    protected $primaryKey = 'order_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['message_blocked_at' => 'datetime', 'photos_changed_at' => 'datetime', 'ready_at' => 'datetime', 'last_boxes' => 'array', 'history' => 'array'];
}
