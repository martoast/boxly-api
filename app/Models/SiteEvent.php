<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A named moment on boxly.mx (SiteEventController::NAMES). */
class SiteEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['props' => 'array', 'created_at' => 'datetime'];
}
