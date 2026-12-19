<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A page view on boxly.mx (see the create_site_visits_table migration). */
class SiteVisit extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['is_landing' => 'boolean', 'created_at' => 'datetime'];
}
