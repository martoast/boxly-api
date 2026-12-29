<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person settled one row of the PO box check. See the create_mailbox_resolutions migration. */
class MailboxResolution extends Model
{
    const REASONS = ['found', 'not_ours', 'returned', 'with_po_box', 'lost', 'duplicate', 'other'];

    protected $fillable = ['notice_id', 'label_scan_id', 'reason', 'note', 'created_by'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
