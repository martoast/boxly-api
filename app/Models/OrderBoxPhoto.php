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
        'replaced_by_id' => 'integer',
        'needs_check' => 'boolean',
        'is_main'     => 'boolean',
        'taken_at'    => 'datetime',
        'hidden_at'   => 'datetime',
        'box'         => 'array',
        'was_box'     => 'array',
        'history'     => 'array',
    ];

    /** What a photo shows: everything on the table, or the packed box. A photo from before (or without it) is 'photo': it counts as what goes in the box. */
    const KINDS = ['table', 'packed'];

    public function packed(): bool
    {
        return $this->kind === 'packed';
    }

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
     * box_changed (the same box, with other measures or weight) | late (it was on a phone while the order changed) | note | main | main_off | owner_changed | retake (this one was taken
     * again instead of another: of, kept = why that one stayed) | replaced (by the photo `photo`) | undone (the retake was taken back). With the name: accounts are renamed and deleted. */
    public function log(string $what, array $extra = []): static
    {
        $this->history = [...($this->history ?? []), ['at' => now()->toIso8601String(), 'by' => auth()->id(), 'what' => $what] + $extra + ['by_name' => auth()->user()?->name]];

        return $this;
    }

    /** What this photo was taken again instead of: {of, done, kept: why that one was not replaced (proof | replaced | deleted)}. Null: an ordinary photo. */
    public function retake(): ?array
    {
        $line = collect($this->history)->firstWhere('what', 'retake');

        return $line ? ['of' => $line['of'], 'done' => ! $line['kept'], 'kept' => $line['kept']] : null;
    }

    /** Who took this photo again and when: {photo, by, at}. Null: it was not replaced (or that was undone). */
    public function replaced(): ?array
    {
        $line = $this->replaced_by_id ? collect($this->history)->where('what', 'replaced')->last() : null;

        return $line ? ['photo' => $this->replaced_by_id, 'by' => $line['by_name'], 'at' => $line['at']] : null;
    }

    public function who(): ?string
    {
        return $this->uploaded_by_name ?: $this->uploaded_by_account ?: $this->uploader?->name;
    }
}
