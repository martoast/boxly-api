<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderBox;
use App\Models\OrderBoxCheck;
use App\Models\OrderBoxHold;
use App\Models\OrderBoxPhoto;
use App\Models\OrderBoxPhotoSetting;
use App\Models\OrderBoxPhotoUpdate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BOX CONTENT PHOTOS (2026-12-29): which box of the order each photo is of, kept right while the order changes.
 *
 * A box is a NUMBER, 1..N (BoxMatch::boxes). The rows of order_boxes are deleted and recreated on every re-bill, so WHOEVER CHANGES THEM does,
 * inside its own transaction:
 *   $before = $photos->boxesLocked($order);  … change the rows …  $photos->rearrange($order, $before, 'rebilled');
 * and whoever merges an order into another calls merge() before deleting it. The photos, the "customer told" marks, the holds and the
 * "sí, es todo" of a box move together. What cannot be told for sure is left without a box, with needs_check and the name of the box it had.
 */
class BoxPhotos
{
    /** False only while a deploy's migration has not run yet: billing must work without these tables. */
    public function ready(): bool
    {
        return Schema::hasTable('order_merges'); // the last one its migration makes
    }

    /** [number => box] of an order. $rows: already loaded ones. */
    public function boxes(Order $order, ?iterable $rows = null): array
    {
        return BoxMatch::boxes($rows ?? OrderBox::where('order_id', $order->id)->get(), $order->id);
    }

    /** The same, holding the order until the transaction ends: an upload and a re-bill never cross. */
    public function boxesLocked(Order $order): array
    {
        Order::whereKey($order->id)->lockForUpdate()->value('id');

        // locking reads: they see what was committed a moment ago, also inside an older transaction
        return $this->boxes($order, OrderBox::where('order_id', $order->id)->lockForUpdate()->get());
    }

    /** What a photo keeps of its box when it is added. */
    public static function snapshot(?array $box, int $total): array
    {
        return ['name' => $box['name'] ?? null, 'sides' => $box['sides'] ?? null, 'weight' => $box['weight'] ?? null, 'total' => $total];
    }

    /** Everything that belongs to a box of this order: its photos (hidden and deleted ones too), what the customer was told, its holds. */
    private function rows(int $orderId): Collection
    {
        return OrderBoxPhoto::withTrashed()->where('order_id', $orderId)->lockForUpdate()->get()->toBase()
            ->concat(OrderBoxPhotoUpdate::where('order_id', $orderId)->lockForUpdate()->get())
            ->concat(OrderBoxHold::where('order_id', $orderId)->lockForUpdate()->get())
            ->concat($this->checksReady() ? OrderBoxCheck::where('order_id', $orderId)->lockForUpdate()->get() : []);
    }

    /** False only while a deploy's migration has not run yet: billing and the lists work without it. */
    public function checksReady(): bool
    {
        return Schema::hasTable('order_box_checks');
    }

    /** The order's boxes changed. $what: rebilled | edited | cleared (for the photo's history). */
    public function rearrange(Order $order, array $before, string $what): void
    {
        if (! $this->ready()) {
            return;
        }
        $after = $this->boxesLocked($order);
        $rows = $this->rows($order->id);
        $settings = OrderBoxPhotoSetting::whereKey($order->id)->lockForUpdate()->first();
        // one box more or less: the order may be complete now, or not any more
        $changed = count($before) !== count($after) && $rows->contains(fn ($row) => $row instanceof OrderBoxPhoto);

        if (! $after) {
            // no boxes at all (a cancelled bill): the photos wait, and find their box again when the order is billed again
            if (! $before || $rows->isEmpty()) {
                return;
            }
            foreach ($rows->whereNotNull('box_number') as $row) {
                $this->takeOut($row, $before[$row->box_number] ?? null, $order, $what, waiting: true);
                $changed = true;
            }
            $this->settings($order->id)->update(['last_boxes' => $this->remember($before)]);
        } else {
            $billedAgain = ! $before;
            $map = BoxMatch::follow($before ?: ($settings?->last_boxes ?? []), $after);
            foreach ($rows as $row) {
                $waiting = $billedAgain && $row->box_number === null && ($row->was_box['waiting'] ?? false);
                if ($row->box_number !== null || $waiting) {
                    $to = $map[$row->box_number !== null ? "{$order->id}:{$row->box_number}" : $row->was_box['key']] ?? null;
                    if ($to === null) {
                        if ($waiting) {
                            $row->forceFill(['was_box' => ['waiting' => false] + $row->was_box])->save(); // its box did not come back
                        } else {
                            $this->takeOut($row, $before[$row->box_number] ?? null, $order, $what);
                        }
                        $changed = true;
                    } else {
                        $changed = $this->putIn($row, $order, $after[$to], $what, $before[$row->box_number ?? 0] ?? null) || $changed;
                    }
                } elseif ($billedAgain && count($after) === 1 && $row instanceof OrderBoxPhoto && ! $row->was_box && ($row->box['total'] ?? 0) === 0
                    && ! collect($row->history)->contains('what', 'moved')) { // "without a box" said by a person stays so
                    // taken before the order had any box, and it got exactly one: that is the box
                    $changed = $this->putIn($row, $order, reset($after), $what) || $changed;
                } elseif ($billedAgain && count($after) === 1 && $row instanceof OrderBoxCheck && ! $row->was_box) {
                    $changed = $this->putIn($row, $order, reset($after), $what) || $changed; // said before the order had its one box
                }
            }
            if ($settings?->last_boxes) $settings->update(['last_boxes' => null]);
        }
        if ($changed) $this->touch($order->id);
    }

    /** Puts a photo, a told mark or a hold in a box. True when that is another place than before. $was: its box until now, when it is the same one. */
    public function putIn(Model $row, Order $order, array $box, string $what, ?array $was = null): bool
    {
        $moved = $row->order_id !== $order->id || $row->box_number !== $box['number'];
        if ($row instanceof OrderBoxPhoto) {
            if ($moved || ($was && [$was['label'], $was['weight']] != [$box['label'], $box['weight']])) $this->logMove($row, $moved ? $what : 'box_changed', $order->id, $box, $was);
            $row->needs_check = false;
        }
        $row->ofOrder($order)->forceFill(['box_number' => $box['number'], 'box_label' => $box['label'], 'was_box' => null])->save();

        return $moved;
    }

    /** Its box is gone or cannot be told from another: no box, and what it was in. $waiting: the box may come back (billed again). */
    private function takeOut(Model $row, ?array $box, Order $order, string $what, bool $waiting = false, ?Order $into = null): void
    {
        if ($row instanceof OrderBoxPhoto) {
            $this->logMove($row, $what, ($into ?? $order)->id, null, $box);
            $row->needs_check = true;
        }
        $row->was_box = ['key' => $box['key'] ?? "{$order->id}:{$row->box_number}", 'number' => $row->box_number, 'label' => $box['label'] ?? $row->box_label,
            'order_number' => $order->order_number, 'waiting' => $waiting];
        $row->forceFill(['box_number' => null])->save();
    }

    public function logMove(OrderBoxPhoto $photo, string $what, int $orderId, ?array $box, ?array $was = null, array $extra = []): void
    {
        $photo->log($what, ['from' => ['order_id' => $photo->order_id, 'box' => $photo->box_number, 'label' => $photo->box_label, 'weight' => $was['weight'] ?? null],
            'to' => ['order_id' => $orderId, 'box' => $box['number'] ?? null, 'label' => $box['label'] ?? null, 'weight' => $box['weight'] ?? null]] + $extra);
    }

    /**
     * A person put a photo that is in review somewhere else (call it before the photo changes): what it shows is there, so its open hold goes
     * along. When other photos of that hold stay, the hold stays with them and the photo gets one of its own, linked to it.
     */
    public function holdsFollow(OrderBoxPhoto $photo, Order $to, ?array $box, array $by = []): void
    {
        $place = ['box_number' => $box['number'] ?? null, 'box_label' => $box['label'] ?? null, 'was_box' => null];
        foreach (OrderBoxHold::whereNull('resolved_at')->whereJsonContains('photo_ids', $photo->id)->lockForUpdate()->get() as $hold) {
            if ($hold->order_id === $to->id && $hold->box_number === $place['box_number']) {
                continue;
            }
            if (OrderBoxPhoto::whereIn('id', $hold->photo_ids)->whereKeyNot($photo->id)->where('order_id', $hold->order_id)->doesntExist()) {
                $hold->ofOrder($to)->forceFill($place)->save();
                continue;
            }
            $new = $hold->replicate(['client_id', 'email_status', 'email_attempts', 'email_claimed_at', 'email_sent_at']);
            $new->ofOrder($to)->forceFill($place + ['photo_ids' => [$photo->id], 'from_hold_id' => $hold->id])->save();
            $hold->update(['photo_ids' => array_values(array_diff($hold->photo_ids, [$photo->id]))]);
            $photo->log('held', ['hold' => $new->id, 'from_hold' => $hold->id] + $by)->hold_id = $new->id;
        }
    }

    /** Why a photo is not replaced by a new one: replaced | deleted (somebody did it already) | proof (of a "no se puede enviar", open or decided). Null: it can be. */
    public function stays(OrderBoxPhoto $photo): ?string
    {
        return match (true) {
            $photo->trashed() => $photo->replaced_by_id ? 'replaced' : 'deleted',
            $photo->hidden_why === 'hold', (bool) $photo->hold_id, OrderBoxHold::whereJsonContains('photo_ids', $photo->id)->exists() => 'proof',
            default => null,
        };
    }

    /**
     * "Volver a tomar": saves $new instead of $old, with its order already held. It takes over being the main photo and being hidden from the
     * customer; its place among the photos: BoxPhotoView. $old null: it never got here (it was deleted on the phone).
     */
    public function retake(?OrderBoxPhoto $old, OrderBoxPhoto $new): void
    {
        $kept = $old ? $this->stays($old) : 'deleted';
        // what a person hid stays hidden: the new one shows the same thing
        if ($old?->hidden_why === 'staff' && ! $new->hidden_at) $new->fill($old->only(['hidden_at', 'hidden_why']));
        $new->log('retake', ['of' => $old?->id, 'kept' => $kept])->fill(['is_main' => ! $kept && $old->is_main])->save();
        if (! $kept) {
            $old->log('replaced', ['photo' => $new->id, 'by_name' => $new->who(), 'main' => $old->is_main])
                ->forceFill(['is_main' => false, 'replaced_by_id' => $new->id, 'deleted_by' => $new->uploaded_by, 'deleted_at' => now()])->save();
        }
    }

    /**
     * The retake of $old is taken back (its order already held; $old is saved by the caller): the new photo is deleted with it. It stays when it
     * became something else since: put in another box, or the proof of a hold. False then.
     */
    public function undoRetake(OrderBoxPhoto $old, OrderBoxPhoto $new, array $by): bool
    {
        $old->replaced_by_id = null;
        if ($new->trashed()) return true;
        if ($this->stays($new) || [$new->order_id, $new->box_number] !== [$old->order_id, $old->box_number]) return false;
        $old->is_main = $new->is_main;
        if ($new->hidden_at && ! $old->hidden_at) $old->fill($new->only(['hidden_at', 'hidden_why']));
        $new->log('undone', ['photo' => $old->id] + $by)->forceFill(['is_main' => false, 'deleted_by' => auth()->id(), 'deleted_at' => now()])->save();

        return true;
    }

    /** Boxes to recognise later: their rows are gone by then; one from another order has no number here. */
    private function remember(array $boxes, bool $own = true): array
    {
        return array_values(array_map(fn ($b) => ['unit' => null, 'number' => $own ? $b['number'] : null] + $b, $boxes));
    }

    /**
     * $source is about to be merged into $target and deleted (call it before its boxes are). Its photos go along. Its box 1 is not the target's
     * box 1: they wait without a box, and when the target has none yet (box prep merges and bills in one go) they find theirs in the new bill.
     */
    public function merge(Order $source, Order $target): void
    {
        if (! $this->ready()) {
            return;
        }
        foreach ([min($source->id, $target->id), max($source->id, $target->id)] as $id) Order::whereKey($id)->lockForUpdate()->value('id');
        $boxes = $this->boxesLocked($source);
        $billed = (bool) $this->boxesLocked($target);
        // said of an order without boxes: together with the other one's things it is not "everything" any more
        if ($this->checksReady()) OrderBoxCheck::whereIn('order_id', [$source->id, $target->id])->whereNull('box_number')->whereNull('was_box')->whereNull('undone_at')->update(['undone_at' => now()]);
        $rows = $this->rows($source->id);
        $old = OrderBoxPhotoSetting::whereKey($source->id)->lockForUpdate()->first();
        foreach ($rows as $row) {
            if ($row->box_number !== null) {
                $this->takeOut($row, $boxes[$row->box_number] ?? null, $source, 'merged', waiting: ! $billed, into: $target);
            } elseif ($row instanceof OrderBoxPhoto) {
                $this->logMove($row, 'merged', $target->id, null);
            }
            if ($billed && ($row->was_box['waiting'] ?? false)) $row->was_box = ['waiting' => false] + $row->was_box;
            $row->ofOrder($target)->save();
        }
        if ($rows->isNotEmpty() || $old) {
            $settings = $this->settings($target->id);
            if (! $billed) {
                $carried = [...$this->remember($boxes, own: false), ...array_map(fn ($b) => ['number' => null] + $b, $old?->last_boxes ?? [])];
                $settings->last_boxes = [...($settings->last_boxes ?? []), ...$carried] ?: null;
            }
            if ($old?->message_blocked_at && ! $settings->message_blocked_at) {
                $settings->fill($old->only(['message_blocked_at', 'message_blocked_by', 'message_blocked_by_name']));
            }
            if ($old?->history) $settings->history = [...($settings->history ?? []), ...array_map(fn ($h) => $h + ['order_number' => $source->order_number], $old->history)];
            $settings->save();
            $old?->delete();
            if ($rows->isNotEmpty()) $this->touch($target->id);
        }
        DB::table('order_merges')->where('into_order_id', $source->id)->update(['into_order_id' => $target->id]);
        DB::table('order_merges')->updateOrInsert(['order_id' => $source->id],
            ['order_number' => $source->order_number, 'into_order_id' => $target->id, 'created_at' => now()]);
    }

    /** The order is about to be deleted: its photos stay, with the number and the customer it had until today. */
    public function orderDeleted(Order $order): void
    {
        if (! $this->ready()) {
            return;
        }
        $of = ['order_number' => $order->order_number, 'customer_id' => $order->user_id, 'customer_name' => $order->user?->name];
        OrderBoxPhoto::withTrashed()->where('order_id', $order->id)->update($of);
        OrderBoxPhotoUpdate::where('order_id', $order->id)->update(['order_number' => $order->order_number]); // it keeps WHO was told
        OrderBoxHold::where('order_id', $order->id)->update($of);
        if ($this->checksReady()) OrderBoxCheck::where('order_id', $order->id)->update($of);
    }

    /** The order was given to another customer (it was opened under the wrong name): who sees its photos changes, and that is written down. */
    public function ownerChanged(Order $order, ?int $from): void
    {
        if (! $this->ready()) {
            return;
        }
        $was = \App\Models\User::whereKey($from)->value('name');
        $now = $order->user()->value('name');
        $photos = OrderBoxPhoto::withTrashed()->where('order_id', $order->id)->lockForUpdate()->get();
        foreach ($photos as $p) {
            $p->log('owner_changed', ['from' => ['customer_id' => $from, 'customer' => $was], 'to' => ['customer_id' => $order->user_id, 'customer' => $now]])
                ->forceFill(['customer_id' => $order->user_id, 'customer_name' => $now])->save();
        }
        OrderBoxHold::where('order_id', $order->id)->update(['customer_id' => $order->user_id, 'customer_name' => $now]); // what was told keeps WHO was told
        if ($this->checksReady()) OrderBoxCheck::where('order_id', $order->id)->update(['customer_id' => $order->user_id, 'customer_name' => $now]);
        if ($photos->isNotEmpty()) $this->touch($order->id);
    }

    /** A deleted order's id for its photos: its own, or the one of the order it was merged into. */
    public function goneId(string $id): ?int
    {
        if (! ctype_digit($id)) {
            return null;
        }
        $has = fn ($id) => $id && OrderBoxPhoto::withTrashed()->where('order_id', $id)->exists() ? (int) $id : null;

        return $has($id) ?? $has(DB::table('order_merges')->where('order_id', $id)->value('into_order_id'));
    }

    /** The order with this id, or the one it was merged into; null when there is none. */
    public function find(int|string|null $id, bool $lock = false): ?Order
    {
        if (! ctype_digit((string) $id)) {
            return null;
        }
        $get = fn ($id) => Order::whereKey($id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($order = $get($id)) {
            return $order;
        }
        $into = DB::table('order_merges')->where('order_id', $id)->value('into_order_id');

        return $into ? $get($into) : null;
    }

    public function settings(int $orderId): OrderBoxPhotoSetting
    {
        // not firstOrCreate: inside an older transaction it does not see the row another request just made, and fails on it
        OrderBoxPhotoSetting::insertOrIgnore(['order_id' => $orderId, 'created_at' => now(), 'updated_at' => now()]);

        return OrderBoxPhotoSetting::whereKey($orderId)->lockForUpdate()->first();
    }

    /**
     * What the customer would see of this order changed (call it when all of it is saved). ready_at: the moment its last box was finished; it stays
     * while the order is complete. $again: allowed after "no avisar", its minutes start over.
     */
    public function touch(int $orderId, bool $again = false): void
    {
        $settings = $this->settings($orderId);
        $settings->photos_changed_at = now();
        if ($this->checksReady()) {
            $complete = app(BoxPhotoView::class)->load(Order::whereKey($orderId)->get(), locked: true)[0]['complete'] ?? false;
            $settings->ready_at = $complete ? (($again ? null : $settings->ready_at) ?? now()) : null;
        }
        $settings->save();
    }

    // ---- "Sí, es todo" ------------------------------------------------------------------------------

    /** What was said of this box and still counts; $number null: of an order without boxes. */
    public function check(int $orderId, ?int $number): ?OrderBoxCheck
    {
        return OrderBoxCheck::where('order_id', $orderId)->where('box_number', $number)->when($number === null, fn ($q) => $q->whereNull('was_box'))->whereNull('undone_at')->orderByDesc('id')->first();
    }

    /**
     * A photo was added to a box, removed from it, restored or taken again (saved already, its order held): written down on what was said of the box,
     * which stays said. Only when every photo of its things was removed and others are added does it have to be said again.
     */
    public function noted(OrderBoxPhoto $photo, int $orderId, ?int $number, string $what, array $by = []): void
    {
        if (! $this->checksReady() || ! $check = $this->check($orderId, $number)) return;
        $others = OrderBoxPhoto::where('order_id', $orderId)->where('box_number', $number)->whereKeyNot($photo->id)->get();
        if ($what === 'added' && $photo->packed() && ! $others->contains->packed()) return; // the last step, not a change
        if ($what === 'added' && ! $photo->packed() && ! $others->contains(fn ($p) => ! $p->packed())) $check->undone_at = now();
        $check->history = [...($check->history ?? []), ['at' => now()->toIso8601String(), 'what' => $what, 'photo' => $photo->id, 'by' => auth()->id()] + $by + ['by_name' => $photo->who()]];
        $check->save();
    }
}
