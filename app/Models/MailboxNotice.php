<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One package the PO box says it received for us. See the create_mailbox_notices migration. */
class MailboxNotice extends Model
{
    protected $fillable = ['source', 'external_id', 'received_at', 'tracking_number', 'carrier', 'text', 'text_from_export', 'media_url', 'raw_type'];

    protected $casts = ['received_at' => 'datetime', 'text_from_export' => 'boolean'];
}
