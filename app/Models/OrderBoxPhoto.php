<?php

namespace App\Models;

use App\Models\Concerns\InBox;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One photo of what went into a box (see App\Services\BoxPhotos). Deleting only hides it: the row and the files always stay. */
class OrderBoxPhoto extends Model
{
    use InBox, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'order_id'    => 'integer',
        'customer_id' => 'integer',
        'box_number'  => 'integer',
        'size'        => 'integer',
        'width'       => 'integer',
        'height'      => 'integer',
        'hold_id'     => 'integer',
        'needs_check' => 'boolean',
        'is_main'     => 'boolean',
        'taken_at'    => 'datetime',
        'hidden_at'   => 'datetime',
        'box'         => 'array',
        'was_box'     => 'array',
        'history'     => 'array',
    ];

    /** The order, or null when it was deleted. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Adds one line to the photo's history (not saved yet). $what: moved | rebilled | edited | cleared | merged | deleted | restored | hidden | shown | held | resolved |
     * box_changed (the same box, with other measures or weight) | late (it was on a phone while the order changed) | note | main | main_off | owner_changed. With the name: accounts are renamed and deleted. */
    public function log(string $what, array $extra = []): static
    {
        $this->history = [...($this->history ?? []), ['at' => now()->toIso8601String(), 'by' => auth()->id(), 'what' => $what] + $extra + ['by_name' => auth()->user()?->name]];

        return $this;
    }

    public function who(): ?string
    {
        return $this->uploaded_by_name ?: $this->uploaded_by_account ?: $this->uploader?->name;
    }
}
