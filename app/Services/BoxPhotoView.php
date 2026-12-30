<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderBox;
use App\Models\OrderBoxCheck;
use App\Models\OrderBoxHold;
use App\Models\OrderBoxPhoto;
use App\Models\OrderBoxPhotoSetting;
use App\Models\OrderBoxPhotoUpdate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * WHAT IS SHOWN OF THE BOX PHOTOS: to the staff (everything), to the customer and in the customer's message (only what they may see). The one
 * place that decides which photos a customer sees: canSee().
 */
class BoxPhotoView
{
    const TZ = 'America/Tijuana';

    public function __construct(private BoxPhotos $photos) {}

    /**
     * Orders with their boxes and everything about their photos, read once for all of them.
     *
     * @param Collection<Order> $orders
     * @return Collection of ['order', 'boxes' => [number => box + photos, visible, main, told, hold, check, done], 'unassigned', 'deleted', 'replaced', 'holds', 'settings', 'no_box', 'complete']
     * @param bool $locked inside a transaction that holds the order: what was committed a moment ago too
     */
    public function load(Collection $orders, bool $locked = false): Collection
    {
        $ids = $orders->pluck('id')->all();
        $orders->loadMissing('user:id,name,phone,email');
        $of = fn (string $model) => $model::whereIn('order_id', $ids)->when($locked, fn ($q) => $q->lockForUpdate())->orderBy('id')->get()->groupBy('order_id');
        [$rows, $told, $holds] = [$of(OrderBox::class), $of(OrderBoxPhotoUpdate::class), $of(OrderBoxHold::class)];
        $checks = $this->photos->checksReady() ? $of(OrderBoxCheck::class) : [];
        $photos = OrderBoxPhoto::withTrashed()->with('uploader:id,name')->whereIn('order_id', $ids)->when($locked, fn ($q) => $q->lockForUpdate())->get()->groupBy('order_id');
        $settings = OrderBoxPhotoSetting::whereIn('order_id', $ids)->get()->keyBy('order_id');

        return $orders->toBase()->map(fn (Order $o) => $this->assemble($o, $this->photos->boxes($o, $rows[$o->id] ?? []),
            collect($photos[$o->id] ?? []), collect($told[$o->id] ?? []), collect($holds[$o->id] ?? []), $settings[$o->id] ?? null, collect($checks[$o->id] ?? [])))->values();
    }

    private function assemble(?Order $order, array $boxes, Collection $photos, Collection $told, Collection $holds, ?OrderBoxPhotoSetting $settings, Collection $checks): array
    {
        // one that was taken again has the place of the first one
        $before = $photos->whereNotNull('replaced_by_id')->keyBy('replaced_by_id');
        $first = function (OrderBoxPhoto $p) use ($before) { while ($old = $before[$p->id] ?? null) $p = $old; return $p; };
        // the packed box first, then its things as they were taken: the same order for the staff and the customer
        $live = $photos->reject->trashed()->sortBy(fn ($p) => [$p->packed() ? 0 : 1, (($f = $first($p))->taken_at ?? $f->created_at)->getTimestamp(), $f->id])->values();
        [$replaced, $deleted] = $photos->filter->trashed()->sortBy('id')->values()->partition(fn ($p) => (bool) $p->replaced_by_id);
        $open = $holds->whereNull('resolved_at');
        $anyBox = $open->contains(fn ($h) => ! isset($boxes[$h->box_number ?? 0])); // it does not say which box: none is shown
        $refs = $order ? BoxMatch::refs($boxes) : [];
        foreach ($boxes as $number => &$b) {
            $b['ref'] = $refs[$number] ?? null;
            $b['id'] = isset($b['unit']) ? (int) $b['unit'] : null; // its order_boxes row, only until the next bill
            $b['photos'] = $live->where('box_number', $number)->values();
            $could = $b['photos']->filter(fn ($p) => $this->canSee($p))->values();
            // a box in review is not shown at all: another photo of it may show the same thing
            $b['held'] = $anyBox || $open->contains('box_number', $number);
            $b['visible'] = $b['held'] ? collect() : $could;
            $b += $this->finished($b['photos'], $checks->where('box_number', $number));
            // the message carries the packed box, unless the staff chose another one. It needs a JPEG
            $can = $could->filter(fn ($p) => $this->jpegPath($p));
            $b['main'] = $can->first(fn ($p) => $p->is_main) ?? $can->last(fn ($p) => $p->packed()) ?? $can->first();
            // told to somebody else (the order was given to another customer since): not told
            $b['told'] = $told->first(fn ($t) => $t->box_number === $number && (! $order || ! $t->customer_id || $t->customer_id === $order->user_id));
            $b['hold'] = $holds->first(fn ($h) => $h->box_number === $number && ! $h->resolved_at);
        }
        unset($b);

        $unassigned = $live->reject(fn ($p) => isset($boxes[$p->box_number ?? 0]))->values();

        return ['order' => $order, 'boxes' => $boxes, 'unassigned' => $unassigned, 'no_box' => $boxes ? null : $this->finished($unassigned, $checks->whereNull('box_number')->whereNull('was_box')), 'deleted' => $deleted->values(), 'replaced' => $replaced->values(),
            'holds' => $holds, 'settings' => $settings, 'complete' => $boxes && collect($boxes)->every(fn ($b) => $b['done'] && $b['visible']->isNotEmpty())];
    }

    /**
     * A box is done when a person said "sí, es todo" AND there is a photo of it packed. Without any photo of its things nothing was said: that is
     * worked out here and not written down, so that restoring them puts everything back.
     */
    private function finished(Collection $photos, Collection $checks): array
    {
        [$packed, $table] = $photos->partition(fn ($p) => $p->packed());
        $check = $table->isEmpty() ? null : $checks->whereNull('undone_at')->last();

        return ['check' => $check, 'packed' => $packed->count(), 'done' => $check && $packed->isNotEmpty()];
    }

    /** What the staff's answers say of it. `packed`: how many photos of the packed box; the others are of its things. */
    private function progress(array $b): array
    {
        return ['done' => $b['done'], 'confirmed_at' => $b['check']?->confirmed_at->toIso8601String(), 'confirmed_by' => $b['check']?->confirmed_by_name, 'confirmed_through' => $b['check']?->source, 'packed' => $b['packed']];
    }

    /** The customer may see this photo (once in a box of their order that is not in review): never a deleted, hidden, held or doubtful one. */
    public function canSee(OrderBoxPhoto $p): bool
    {
        return ! $p->trashed() && ! $p->hidden_at && ! $p->hold_id && ! $p->needs_check && $p->box_number !== null;
    }

    /** For one photo on its own; a whole order is read once in assemble(). */
    private function boxInReview(OrderBoxPhoto $p): bool
    {
        return OrderBoxHold::where('order_id', $p->order_id)->whereNull('resolved_at')->where(fn ($q) => $q->whereNull('box_number')->orWhere('box_number', $p->box_number))->exists();
    }

    /** Why the customer's message must not go out now, or null: off (customers get no messages, or do not see the photos) | cancelled | hold | staff. */
    public function blocked(array $o): ?string
    {
        return match (true) {
            ! config('box_photos.customer_visible'), ! config('box_photos.messages_on') => 'off',
            $o['order']?->status === Order::STATUS_CANCELLED => 'cancelled',
            $o['holds']->contains(fn ($h) => ! $h->resolved_at) => 'hold',
            (bool) $o['settings']?->message_blocked_at => 'staff',
            default => null,
        };
    }

    // ---- staff ------------------------------------------------------------------------------------

    /** The order's own line, the same in the day's list and on the order. */
    public function line(array $o): array
    {
        $order = $o['order'];
        $changed = $o['settings']?->photos_changed_at;
        $ready = $o['complete'] ? $o['settings']?->ready_at : null;
        $told = collect($o['boxes'])->pluck('told')->filter();

        return [
            'order_id' => $order->id, 'order_number' => $order->order_number, 'customer' => $order->user?->name, 'customer_id' => $order->user_id, 'status' => $order->status,
            'ship_date' => $order->planned_ship_date?->toDateString(), 'order_deleted' => false,
            'last_photo_at' => $changed?->toIso8601String(),
            'ready_at' => $ready?->toIso8601String(), 'messages_on' => (bool) config('box_photos.messages_on'),
            'notify_at' => $ready && ! $this->blocked($o) && $told->count() < count($o['boxes']) ? $ready->copy()->addMinutes(config('box_photos.notice_minutes'))->toIso8601String() : null,
            'told_at' => $told->count() && $told->count() === count($o['boxes']) ? $told->max('sent_at')->toIso8601String() : null,
            'message_blocked' => (bool) $o['settings']?->message_blocked_at,
            'message_blocked_at' => $o['settings']?->message_blocked_at?->toIso8601String(), 'message_blocked_by' => $o['settings']?->message_blocked_by_name,
            'customer_visible' => (bool) config('box_photos.customer_visible'),
        ];
    }

    /** One order of the day's list or of a search: counts and a small picture. */
    public function card(array $o): array
    {
        return $this->line($o) + [
            'boxes' => array_values(array_map(fn ($b) => $this->box($b), $o['boxes'])),
            'no_box' => $o['no_box'] ? $this->progress($o['no_box']) : null, // an order without boxes yet: its photos are the `unassigned` ones
            'unassigned' => $o['unassigned']->count(),
            'unassigned_thumb' => ($p = $o['unassigned']->first(fn ($p) => $p->packed()) ?? $o['unassigned']->last()) ? $this->thumb($p) : null,
            'needs_check' => $o['unassigned']->filter(fn ($p) => $p->needs_check || $p->box_number !== null)->count(),
            'holds' => $o['holds']->whereNull('resolved_at')->map(fn ($h) => $this->hold($h))->values(),
        ];
    }

    /** One box of that list. */
    public function box(array $b): array
    {
        return ['number' => $b['number'], 'label' => $b['label'], 'ref' => $b['ref'], 'box_id' => $b['id'], 'photos' => $b['photos']->count(), 'visible' => $b['visible']->count(),
            'thumb' => ($p = $b['main'] ?? $b['photos']->first()) ? $this->thumb($p) : null, 'told_at' => $b['told']?->sent_at->toIso8601String(), 'hold' => $b['hold'] ? $this->hold($b['hold']) : null] + $this->progress($b);
    }

    /** The order's photos, per box. `changes`: what was added, removed or taken again after "sí, es todo". `replaced`: the ones that were taken again ("Fotos anteriores"); `deleted` does not count them. */
    public function detail(array $o, bool $withDeleted = false): array
    {
        return [
            'order' => $o['order'] ? $this->line($o) + ['message_history' => $o['settings']?->history ?? []] : null,
            'boxes' => array_values(array_map(fn ($b) => ['number' => $b['number'], 'label' => $b['label'], 'ref' => $b['ref'], 'box_id' => $b['id'], 'told_at' => $b['told']?->sent_at->toIso8601String(), 'told_photo_id' => $b['told']?->photo_id,
                'hold' => $b['hold'] ? $this->hold($b['hold']) : null, 'photos' => $b['photos']->map(fn ($p) => ($b['held'] ? ['visible' => false] : []) + $this->photo($p, $b['main']?->id === $p->id))] + $this->progress($b) + ['changes' => $b['check']?->history ?? []], $o['boxes'])),
            'no_box' => $o['no_box'] ? $this->progress($o['no_box']) : null,
            'unassigned' => $o['unassigned']->map(fn ($p) => $this->photo($p)),
            'deleted' => $o['deleted']->count(),
            'replaced' => $o['replaced']->map(fn ($p) => $this->photo($p)),
            'holds' => $o['holds']->map(fn ($h) => $this->hold($h))->values(),
        ] + ($withDeleted ? ['deleted_photos' => $o['deleted']->map(fn ($p) => $this->photo($p))] : []);
    }

    /** A deleted order, put together from what its photos remember; null when there are none. */
    public function gone(int $orderId): ?array
    {
        $photos = OrderBoxPhoto::withTrashed()->with('uploader:id,name')->where('order_id', $orderId)->orderBy('id')->get();
        if ($photos->isEmpty()) {
            return null;
        }
        $boxes = [];
        foreach ($photos->whereNotNull('box_number')->sortBy('box_number') as $p) {
            $boxes[$p->box_number] ??= ['number' => $p->box_number, 'label' => $p->box_label];
        }
        $holds = OrderBoxHold::where('order_id', $orderId)->orderBy('id')->get();
        $o = $this->assemble(null, $boxes, $photos->toBase(), OrderBoxPhotoUpdate::where('order_id', $orderId)->get()->toBase(), $holds->toBase(), null, $this->photos->checksReady() ? OrderBoxCheck::where('order_id', $orderId)->get()->toBase() : collect());

        return $o + ['gone' => ['order_id' => $orderId, 'order_number' => $photos[0]->order_number, 'customer' => $photos[0]->customer_name, 'customer_id' => $photos[0]->customer_id, 'status' => null,
            'ship_date' => null, 'order_deleted' => true, 'last_photo_at' => null, 'ready_at' => null, 'messages_on' => false, 'notify_at' => null, 'told_at' => null, 'message_blocked' => false, 'customer_visible' => false]];
    }

    public function goneDetail(array $o, bool $withDeleted = false): array
    {
        return ['order' => $o['gone']] + $this->detail($o, $withDeleted);
    }

    public function goneCard(array $o): array
    {
        return $o['gone'] + ['boxes' => array_values(array_map(fn ($b) => ['number' => $b['number'], 'label' => $b['label'], 'photos' => $b['photos']->count(), 'visible' => 0,
            'thumb' => $b['photos']->first() ? $this->thumb($b['photos']->first()) : null, 'told_at' => $b['told']?->sent_at->toIso8601String(), 'hold' => null] + $this->progress($b), $o['boxes'])),
            'unassigned' => $o['unassigned']->count(), 'needs_check' => 0, 'holds' => []];
    }

    /** One photo, for staff. `main`: the one the message carries (chosen, or the first the customer sees). */
    public function photo(OrderBoxPhoto $p, ?bool $main = null): array
    {
        $jpeg = $this->jpegPath($p);
        $shows = $p->display_path ?? ($p->mime === 'image/heic' ? null : $p->path);

        return [
            'id' => $p->id, 'order_id' => $p->order_id, 'box_number' => $p->box_number, 'box_label' => $p->box_label, 'kind' => in_array($p->kind, OrderBoxPhoto::KINDS, true) ? $p->kind : null, 'client_id' => $p->client_id,
            'url' => $shows ? $this->url($shows) : null, 'thumb_url' => $this->thumb($p), 'original_url' => $this->url($p->path),
            'preview_missing' => $jpeg === null, 'mime' => $p->mime, 'size' => $p->size, 'width' => $p->width, 'height' => $p->height,
            'taken_at' => $p->taken_at?->toIso8601String(), 'created_at' => $p->created_at->toIso8601String(), 'time_label' => $p->taken_at ? 'Tomada' : 'Recibida',
            'by' => $p->who(), 'account' => $p->uploaded_by_account, 'source' => $p->source, 'note' => $p->note,
            'main' => (bool) ($main ?? $p->is_main), 'hidden' => (bool) $p->hidden_at, 'on_hold' => (bool) $p->hold_id, 'visible' => $this->canSee($p) && ($main !== null || ! $this->boxInReview($p)),
            'needs_check' => $p->needs_check, 'was_box' => $p->wasBoxWords() ? 'estaba en ' . $p->wasBoxWords() : null,
            'deleted' => $p->trashed(), 'deleted_at' => $p->deleted_at?->toIso8601String(), 'replaced' => $p->replaced(), 'retake' => $p->retake(), 'history' => $p->history ?? [],
        ];
    }

    public function hold(OrderBoxHold $h): array
    {
        return [
            'id' => $h->id, 'order_id' => $h->order_id, 'box_number' => $h->box_number, 'box_label' => $h->box_label, 'was_box' => $h->wasBoxWords(), 'title' => 'Revisar: puede que no se pueda enviar',
            'reason' => $h->reason, 'reason_text' => OrderBoxHold::REASONS[$h->reason] ?? $h->reason, 'note' => $h->note, 'photo_ids' => $h->photo_ids, 'from_hold_id' => $h->from_hold_id, 'by' => $h->created_by_name, 'created_at' => $h->created_at->toIso8601String(),
            'resolved_at' => $h->resolved_at?->toIso8601String(), 'resolved_by' => $h->resolved_by_name, 'resolution' => $h->resolution, 'resolution_text' => OrderBoxHold::RESOLUTIONS[$h->resolution] ?? null, 'resolution_note' => $h->resolution_note,
        ];
    }

    // ---- the customer -----------------------------------------------------------------------------

    /** What the customer sees of their own order: no names, no notes, nothing about hidden photos, and never the original (it says where it was taken). */
    public function forCustomer(array $o): array
    {
        $boxes = array_map(fn ($b) => ['number' => $b['number'], 'label' => $b['label'], 'photos' => $b['visible']->filter(fn ($p) => $this->jpegPath($p))->map(fn ($p) => [
            'id' => $p->id, 'url' => $this->url($this->jpegPath($p)), 'thumb_url' => $this->thumb($p), 'width' => $p->width, 'height' => $p->height,
            'taken_at' => $p->taken_at?->toIso8601String(), 'created_at' => $p->created_at->toIso8601String(), 'time_label' => $p->taken_at ? 'Tomada' : 'Recibida',
        ])->values()], $o['boxes']);

        return ['boxes_total' => count($boxes), 'boxes' => array_values(array_filter($boxes, fn ($b) => $b['photos']->isNotEmpty()))];
    }

    /** One line per box for Suite's WhatsApp. */
    public function messages(array $o): array
    {
        $u = $o['order']->user;
        $out = [];
        foreach ($o['boxes'] as $b) {
            // a box in review comes too, without its photo: the hold is said on every box of the order
            if ($b['visible']->isEmpty() && ! ($b['held'] && $b['photos']->isNotEmpty())) {
                continue;
            }
            $main = $b['held'] ? null : $b['main'];
            $out[] = [
                'customer' => ['id' => $o['order']->user_id, 'name' => $u?->name, 'phone' => $u?->phone, 'email' => $u?->email],
                'order_id' => $o['order']->id, 'order_number' => $o['order']->order_number, 'order_url' => rtrim(config('app.frontend_url'), '/') . "/app/orders/{$o['order']->id}",
                'ship_date' => $o['order']->planned_ship_date?->toDateString(),
                'box_number' => $b['number'], 'boxes_total' => count($o['boxes']), 'box_label' => $b['label'],
                'main_photo' => $main ? ['id' => $main->id, 'jpeg_url' => $this->url($this->jpegPath($main), now()->addHours(config('box_photos.message_url_hours')))] : null,
                'photo_count' => $b['visible']->count(),
                'last_photo_at' => $o['settings']?->photos_changed_at?->toIso8601String(),
                'order_complete' => $o['complete'],
                'ready_at' => $o['complete'] ? $o['settings']?->ready_at?->toIso8601String() : null,
                'told_at' => $b['told']?->sent_at->toIso8601String(),
                'message_blocked' => $this->blocked($o) ?? ($main ? null : 'no_preview'),
            ];
        }

        return $out;
    }

    // ---- files ------------------------------------------------------------------------------------

    /** The JPEG a customer (and WhatsApp) can get: the copy, never the original (it says where it was taken). Null: not made yet (boxly:box-photo-copies). */
    private function jpegPath(OrderBoxPhoto $p): ?string
    {
        return $p->display_path;
    }

    private function thumb(OrderBoxPhoto $p): ?string
    {
        $path = $p->thumb_path ?? $p->display_path ?? ($p->mime === 'image/heic' ? null : $p->path);

        return $path ? $this->url($path) : null;
    }

    private function url(string $path, ?\DateTimeInterface $until = null): string
    {
        return Storage::disk('spaces')->temporaryUrl($path, $until ?? now()->addMinutes(config('box_photos.url_minutes')));
    }
}
