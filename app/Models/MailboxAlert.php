<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Something the PO box check's alert email told, or will never tell again. See the create_mailbox_alerts migration. */
class MailboxAlert extends Model
{
    protected $fillable = ['event_key', 'kind', 'status', 'subject', 'refs', 'attempts', 'claimed_at', 'sent_at'];

    protected $casts = ['refs' => 'array', 'claimed_at' => 'datetime', 'sent_at' => 'datetime'];
}
