<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One visit to the PO box and what its receipt charged. See the create_mailbox_pickups migration. */
class MailboxPickup extends Model
{
    protected $fillable = ['picked_up_at', 'charged_count', 'charged_amount_cents', 'currency', 'source', 'external_id', 'note', 'gap_settled', 'gap_note', 'created_by'];

    protected $casts = ['picked_up_at' => 'datetime', 'charged_count' => 'integer', 'charged_amount_cents' => 'integer', 'gap_settled' => 'integer'];
}
