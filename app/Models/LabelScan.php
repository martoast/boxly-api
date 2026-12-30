<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A package that arrived at the warehouse, read off its label photo. See the create_label_scans migration. */
class LabelScan extends Model
{
    /** A person said at the scanner whose package this is NOT (2026-12-08): reason → match_status. Never in arrivals. */
    const DISMISSED = ['not_customer' => 'not_customer', 'return' => 'return', 'staff' => 'staff_ok'];

    protected $fillable = [
        'visit_id', // the PO box pickup it was scanned in (App\Services\MailboxVisits)
        'scan_key',
        'location',
        'batch',
        'tracking_number',
        'carrier',
        'other_tracking',
        'recipient_name',
        'suite',
        'user_id',
        'match_status',
        'match_why',
        'suggested_user_id',
        'ship_from',
        'store_order_numbers',
        'barcodes',
        'model_tracking_read',
        'confidence',
        'needs_check',
        'cleared_at',
        'image_path',
        'image_url',
        'timing',
        'created_by',
    ];

    protected $casts = [
        'other_tracking'      => 'array',
        'store_order_numbers' => 'array',
        'barcodes'            => 'array',
        'timing'              => 'array',
        'needs_check'         => 'boolean',
        'cleared_at'          => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The customer the label names (see App\Services\LabelScanMatcher), when one was matched or assigned. */
    /** LIKELY: the one customer this scan could be, waiting for a person to confirm. */
    public function suggested(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suggested_user_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
