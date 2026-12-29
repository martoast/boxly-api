<?php

namespace App\Models;

use App\Models\Concerns\InBox;
use Illuminate\Database\Eloquent\Model;

/** "Revisar: puede que no se pueda enviar": our own flag on a box, open until a person decides. Never deleted. */
class OrderBoxHold extends Model
{
    use InBox;

    /** The words staff read, by key. */
    const REASONS = [
        'liquidos'    => 'Líquidos o aerosoles',
        'baterias'    => 'Baterías',
        'medicinas'   => 'Medicinas o suplementos',
        'alimentos'   => 'Alimentos o plantas',
        'armas'       => 'Armas o réplicas',
        'falsificado' => 'Falsificado',
        'otro'        => 'Otro',
    ];

    const RESOLUTIONS = ['enviar' => 'Sí se envía', 'devolver' => 'Se devuelve', 'retirado' => 'Se retiró de la caja', 'otro' => 'Otro'];

    protected $guarded = ['id'];

    protected $casts = [
        'order_id'         => 'integer',
        'box_number'       => 'integer',
        'photo_ids'        => 'array',
        'from_hold_id'     => 'integer',
        'was_box'          => 'array',
        'resolved_at'      => 'datetime',
        'email_claimed_at' => 'datetime',
        'email_sent_at'    => 'datetime',
    ];
}
