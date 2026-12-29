<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One pickup at the PO box done with the guided flow (App\Services\MailboxVisits). See the create_mailbox_visits migration. */
class MailboxVisit extends Model
{
    const ANSWERS = ['all', 'rest_given', 'not_there'];

    protected $fillable = ['location', 'started_at', 'started_by', 'people', 'expected', 'counted', 'clerk_answer', 'scanning_at', 'finished_at', 'result', 'left_count', 'pickup_id'];

    protected $casts = ['started_at' => 'datetime', 'scanning_at' => 'datetime', 'finished_at' => 'datetime', 'people' => 'array',
        'expected' => 'integer', 'counted' => 'integer', 'left_count' => 'integer', 'pickup_id' => 'integer', 'started_by' => 'integer'];

    public function pickup(): BelongsTo
    {
        return $this->belongsTo(MailboxPickup::class, 'pickup_id');
    }
}
