<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderBox;
use App\Models\OrderBoxCheck;
use App\Models\OrderBoxHold;
use App\Models\OrderBoxPhoto;
use App\Models\OrderBoxPhotoUpdate;
use App\Models\User;
use App\Services\BoxMatch;
use App\Services\BoxPackages;
use App\Services\BoxPhotoImages;
use App\Services\BoxPhotos;
use App\Services\BoxPhotoView;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * BOX CONTENT PHOTOS ("Fotos de la caja", Alex 2026-12-29): what went into each customer's box, taken while packing. Mounted under /admin and
 * /employee (warehouse). Which box a photo is of while the order changes: App\Services\BoxPhotos. What is shown and to whom: BoxPhotoView.
 * Errors are in words a person (or Suite's assistant) can repeat. {order} takes the id of an order that was merged into another, too.
 */
class AdminBoxPhotoController extends Controller
{
    private const MAX_MB = 25;

    public function __construct(private BoxPhotos $photos, private BoxPhotoView $view) {}

    // ---- lists ------------------------------------------------------------------------------------

    /**
     * The orders that ship on a day with their boxes and how many photos each has. Query: date (YYYY-MM-DD, Tijuana; default today). Returns
     * orders [{order_id, order_number, customer, boxes: [{number, label, photos, visible, thumb, told_at, hold}], unassigned, needs_check, holds,
     * last_photo_at, ready_at, notify_at, told_at, message_blocked, packages}] and pending: the boxes of the 7 days before that are not done. A box
     * is `done` when a person said "sí, es todo" (confirmed_at, confirmed_by) and there is a photo of it packed. packages: how many arrived for that
     * customer since their order before this one, or null when it is none or not certain (BoxPackages).
     */
    public function day(Request $request)
    {
        $request->validate(['date' => 'nullable|date_format:Y-m-d'], ['date.date_format' => 'La fecha va así: 2026-12-29.']);
        $today = Carbon::now(BoxPhotoView::TZ)->toDateString();
        $date = $request->input('date') ?: $today;
        $on = fn (string $from, string $to) => Order::whereDate('planned_ship_date', '>=', $from)->whereDate('planned_ship_date', '<=', $to)
            ->where('status', '!=', Order::STATUS_CANCELLED)->orderBy('planned_ship_date')->orderBy('id')->get();

        $pending = [];
        $start = config('box_photos.start_date')
            ?: (($first = OrderBoxPhoto::withTrashed()->min('created_at')) ? Carbon::parse($first, 'UTC')->setTimezone(BoxPhotoView::TZ)->toDateString() : null);
        $from = max($start ?? '9999', Carbon::parse($date)->subDays(7)->toDateString());
        $to = min(Carbon::parse($date)->subDay()->toDateString(), Carbon::parse($today)->subDay()->toDateString());
        if ($from <= $to) {
            $late = $this->view->load($on($from, $to));
            $arrived = $this->arrived($late);
            foreach ($late as $o) {
                foreach ($o['boxes'] as $b) {
                    if (! $b['done']) $pending[] = ['order_id' => $o['order']->id, 'order_number' => $o['order']->order_number, 'customer' => $o['order']->user?->name,
                        'ship_date' => $o['order']->planned_ship_date->toDateString(), 'boxes_total' => count($o['boxes']), 'unassigned' => $o['unassigned']->count(), 'packages' => $arrived[$o['order']->id] ?? null] + $this->view->box($b);
                }
            }
        }

        return response()->json(['success' => true, 'date' => $date, 'today' => $today, 'customer_visible' => (bool) config('box_photos.customer_visible'),
            'messages_on' => (bool) config('box_photos.messages_on'), 'orders' => $this->cards($this->view->load($on($date, $date))), 'pending' => $pending]);
    }

    private function arrived(\Illuminate\Support\Collection $loaded): array
    {
        try {
            return $this->photos->checksReady() ? app(BoxPackages::class)->counts($loaded->pluck('order')) : [];
        } catch (\Throwable $e) {
            Log::error('box photos: the packages that arrived could not be counted', ['error' => $e->getMessage()]);

            return []; // a help, never a reason to be without the list
        }
    }

    private function cards(\Illuminate\Support\Collection $loaded): \Illuminate\Support\Collection
    {
        $arrived = $this->arrived($loaded);

        return $loaded->map(fn ($o) => $this->view->card($o) + ['packages' => $arrived[$o['order']->id] ?? null]);
    }

    /**
     * Orders by customer name, phone, email or order number, newest first (at most 10), in the same shape as the day's list. After them, at most
     * 10 more that were deleted and have photos (order_deleted: true). The number of one that was merged finds the one it was merged into. more:
     * there are others that did not fit.
     */
    public function search(Request $request)
    {
        $data = $request->validate(['search' => 'required|string|min:2|max:100'], ['search.*' => 'Escribe al menos 2 letras del nombre, el teléfono, el correo o el número de orden.']);
        $text = trim(str_replace(['%', '\\'], '', $data['search']));
        $words = array_slice(preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY), 0, 6);
        abort_unless($words, 422, 'Escribe al menos 2 letras del nombre, el teléfono, el correo o el número de orden.');
        $digits = substr(preg_replace('/\D/', '', $text), -10);
        $isPhone = strlen($digits) >= 7 && ! preg_match('/[a-z]/i', $text);

        $people = User::where(fn ($q) => $q->where(function ($q) use ($words) { foreach ($words as $w) $q->where('name', 'like', "%{$w}%"); })->orWhere('email', 'like', "%{$text}%")
            ->when($isPhone, fn ($q) => $q->orWhere('phone', 'like', "%{$digits}%")))->select('id');
        $merged = DB::table('order_merges')->where('order_number', 'like', "%{$text}%")->limit(10)->pluck('into_order_id');
        $orders = Order::where(fn ($q) => $q->where('order_number', 'like', "%{$text}%")->orWhereIn('user_id', $people)->orWhereIn('id', $merged))->orderByDesc('created_at')->orderByDesc('id')->limit(11)->get();
        $gone = OrderBoxPhoto::withTrashed()->whereNotIn('order_id', Order::select('id'))->where(fn ($q) => $q->where('order_number', 'like', "%{$text}%")->orWhereIn('customer_id', $people)->orWhereIn('order_id', $merged)
            ->orWhere(function ($q) use ($words) { foreach ($words as $w) $q->where('customer_name', 'like', "%{$w}%"); }))->distinct()->orderByDesc('order_id')->limit(11)->pluck('order_id');

        return response()->json(['success' => true, 'more' => $orders->count() > 10 || $gone->count() > 10, 'orders' => $this->cards($this->view->load($orders->take(10)))
            ->concat($gone->take(10)->map(fn ($id) => $this->view->goneCard($this->view->gone($id))))->values()]);
    }

    /**
     * An order's box photos: {order, boxes: [{number, label, told_at, hold, done, confirmed_at, confirmed_by, changes, photos}], packages, unassigned, deleted (how many), holds}. Query: with_deleted=1
     * adds deleted_photos. Works for a deleted order that has photos (order.order_deleted: true).
     */
    public function show(Request $request, string $order)
    {
        $found = $this->photos->find($order);
        if ($found) {
            $loaded = $this->view->load(Order::whereKey($found->id)->get());
            $detail = $this->view->detail($loaded[0], $request->boolean('with_deleted')) + ['packages' => $this->arrived($loaded)[$found->id] ?? null];
        } else {
            $gone = ($id = $this->photos->goneId($order)) ? $this->view->gone($id) : null;
            if (! $gone) $this->refuse(404, 'order_not_found', 'No encontré esa orden.');
            $detail = $this->view->goneDetail($gone, $request->boolean('with_deleted'));
        }

        return response()->json(['success' => true] + $detail);
    }

    // ---- one photo --------------------------------------------------------------------------------

    /**
     * Save ONE photo of what goes into a box (multipart). file: jpg, png, webp or heic, up to 25 MB; client_id: made by the phone, the same id
     * never saves twice (200 with the photo as it is now, wherever it is). box_number: not needed when the order has one box; without it an order
     * with several keeps the photo "sin caja asignada". box_label and box_ref: the box's label and ref as the phone had them; when that box
     * has another number by now the photo goes to it, and when it is gone, or cannot be told from another, the photo is saved to be checked (also
     * always when {order} is one that was merged into another: its box 1 is not this one's). duplicate_of: the order already has the same picture. preview: the phone's own JPEG of a HEIC. for_hold=1: keep it from
     * the customer until its hold arrives. replaces: "volver a tomar", the id (or the client_id) of the photo this one is taken instead of: it goes in
     * the box that one is in now, whatever box_number says, and that one leaves the screen for the record in the same moment (restore undoes both);
     * photo.retake says whether it was replaced or why not. kind: table (what goes in the box, laid out) | packed (the box, full); a photo taken again
     * keeps the kind of the old one. Also taken_at, note, source (app | pal | admin), uploaded_by_name.
     */
    public function store(Request $request, string $order)
    {
        $data = $request->validate([
            'client_id' => 'required|string|max:100', 'box_number' => 'nullable|integer|min:1', 'box_label' => 'nullable|string|max:255', 'box_ref' => 'nullable|string|max:100', 'taken_at' => 'nullable|date', 'note' => 'nullable|string|max:500',
            'source' => 'nullable|in:app,pal,admin', 'uploaded_by_name' => 'nullable|string|max:255', 'for_hold' => 'nullable|boolean', 'kind' => 'nullable|in:' . implode(',', OrderBoxPhoto::KINDS), 'replaces' => 'nullable|regex:/^[\w-]{1,100}$/',
        ], ['client_id.*' => 'Falta el identificador de la foto (client_id): evita que se guarde dos veces.', 'taken_at.*' => 'No entendí la fecha de la foto (taken_at).', 'kind.*' => 'Di qué muestra la foto (kind): table (todo sobre la mesa) o packed (la caja ya empacada).', 'replaces.*' => 'No encontré la foto que se quiere cambiar.', 'note.max' => 'La nota puede tener hasta 500 letras.']);
        if ($same = $this->sameClientId($data['client_id'], $request, true)) {
            return $same;
        }
        [$file, $mime] = $this->photoFile($request);
        $found = $this->photos->find($order) ?? $this->refuse(404, 'order_not_found', 'Esa orden ya no existe. Elige en qué orden va la foto.');
        $old = empty($data['replaces']) ? null : $this->toReplace((string) $data['replaces'], (int) $order, $found);
        if ($old) $found = $this->photos->find($old->order_id) ?? $this->refuse(404, 'order_not_found', 'La orden de esa foto ya no existe. Elige en qué orden va la nueva.');
        elseif (empty($data['box_label']) && $found->id === (int) $order) $this->boxOf($found, $this->photos->boxes($found), $data['box_number'] ?? null); // refused before the file is stored

        $folder = 'box-photos/' . now()->format('Y-m') . "/{$found->id}/" . Str::random(20);
        $copies = app(BoxPhotoImages::class)->copies($file->getRealPath(), $mime, $this->preview($request));
        $paths = ['path' => "{$folder}/original." . ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic'][$mime],
            'display_path' => $copies['display'] ? "{$folder}/photo.jpg" : null, 'thumb_path' => $copies['thumb'] ? "{$folder}/thumb.jpg" : null];
        BoxPhotoImages::put($paths['path'], fopen($file->getRealPath(), 'rb'), $mime) || $this->refuse(500, 'not_saved', 'No se pudo guardar la foto. Intenta de nuevo.');
        if ($paths['display_path'] && ! BoxPhotoImages::put($paths['display_path'], $copies['display'], 'image/jpeg')) $paths['display_path'] = null;
        if ($paths['thumb_path'] && ! BoxPhotoImages::put($paths['thumb_path'], $copies['thumb'], 'image/jpeg')) $paths['thumb_path'] = null;

        $taken = $this->time($data['taken_at'] ?? null);
        try {
            $photo = DB::transaction(function () use ($order, $data, $request, $file, $mime, $paths, $copies, $taken, $old, &$twin) {
                $o = $this->photos->find($old->order_id ?? $order, lock: true) ?? $this->refuse(404, 'order_not_found', 'Esa orden ya no existe. Elige en qué orden va la foto.');
                $boxes = $this->photos->boxesLocked($o);
                if ($old) {
                    $old = OrderBoxPhoto::withTrashed()->whereKey($old->id)->lockForUpdate()->first();
                    if ($old->order_id !== $o->id) $this->refuse(503, 'changed', 'La foto acaba de cambiar de orden. Se intenta de nuevo sola.'); // the phone asks again
                }
                [$box, $lost, $check] = $old ? $this->boxOfOld($old, $boxes) : $this->boxAsSeen($o, $boxes, (int) $order, $data, $taken);
                $sha = hash_file('sha256', $file->getRealPath());
                $twin = OrderBoxPhoto::where('order_id', $o->id)->where('sha256', $sha)->when($old && ! $this->photos->stays($old), fn ($q) => $q->whereKeyNot($old->id))->orderBy('id')->first(); // kept anyway: evidence is never dropped
                $photo = new OrderBoxPhoto($paths + [
                    'box_number' => $box['number'] ?? null, 'box_label' => $box['label'] ?? $lost['label'] ?? null, 'box' => BoxPhotos::snapshot($box, count($boxes)), 'was_box' => $lost, 'needs_check' => $check,
                    'kind' => $old->kind ?? $data['kind'] ?? 'photo', 'mime' => $mime, 'size' => $file->getSize(), 'width' => $copies['width'], 'height' => $copies['height'], 'sha256' => $sha,
                    'client_id' => $data['client_id'], 'taken_at' => $taken, 'note' => $data['note'] ?? null, 'source' => $data['source'] ?? 'app',
                    'uploaded_by' => $request->user()->id, 'uploaded_by_name' => $data['uploaded_by_name'] ?? null, 'uploaded_by_account' => $request->user()->name,
                ] + ($request->boolean('for_hold') ? ['hidden_at' => now(), 'hidden_why' => 'hold'] : []));
                if ((int) $order !== $o->id || $lost || (isset($data['box_number']) && $photo->box_number !== (int) $data['box_number'])) {
                    $photo->log('late', ['from' => ['order_id' => (int) $order, 'box' => $data['box_number'] ?? null, 'label' => $data['box_label'] ?? null], 'to' => ['order_id' => $o->id, 'box' => $photo->box_number, 'label' => $box['label'] ?? null]]);
                }
                $photo->ofOrder($o);
                empty($data['replaces']) ? $photo->save() : $this->photos->retake($old, $photo);
                $this->photos->noted($photo, $o->id, $photo->box_number, $photo->retake()['done'] ?? false ? 'retaken' : 'added');
                $this->photos->touch($o->id);

                return $photo;
            }, 3);
        } catch (\Throwable $e) {
            // the photo may be saved and only the answer lost: its files go only when it is certain that nothing points at them
            try {
                if (OrderBoxPhoto::withTrashed()->where('path', $paths['path'])->doesntExist()) Storage::disk('spaces')->delete(array_values(array_filter($paths)));
            } catch (\Throwable $check) {
                Log::channel('stderr')->warning('box photo: files left behind', ['path' => $paths['path'], 'error' => $check->getMessage()]);
            }
            // the same photo arrived twice at once: the other one was first
            if ($e instanceof UniqueConstraintViolationException && $same = $this->sameClientId($data['client_id'], $request)) {
                return $same;
            }
            throw $e;
        }

        return response()->json(['success' => true, 'photo' => $this->view->photo($photo) + ['duplicate_of' => $twin?->id], 'message' => ($photo->retake()['done'] ?? false ? 'Foto cambiada: ' : 'Foto guardada: ') . $this->place($photo) . '.' . $this->retakeWords($photo)
            . ($photo->needs_check ? ' La caja cambió: revisa en cuál va.' : ($photo->box_number === null && $photo->box['total'] > 1 ? " La orden tiene {$photo->box['total']} cajas: di en cuál va." : ''))
            . ($twin ? ' OJO: esta misma foto ya está en ' . ($twin->box_number ? "Caja {$twin->box_number}" : 'la orden, sin caja asignada') . '. Se guardaron las dos; borra la que sobre.' : '')
            . ($copies['display'] ? '' : ' No se pudo hacer la copia para verla en pantalla; el original está guardado.')], 201);
    }

    /**
     * Change a photo: move it (order_id and/or box_number; box_number null = without a box), write its note, hide it from the customer or show it
     * again (hidden), say what it shows (kind: table | packed), or make it the box's main photo (main: the one the customer's message carries). Send only what changes. by_name: who, when the
     * key is shared.
     */
    public function update(Request $request, int $photo)
    {
        $data = $request->validate(['order_id' => 'nullable|integer', 'box_number' => 'nullable|integer|min:1', 'note' => 'nullable|string|max:500', 'hidden' => 'sometimes|boolean', 'main' => 'sometimes|boolean', 'kind' => 'sometimes|in:' . implode(',', OrderBoxPhoto::KINDS), 'by_name' => 'nullable|string|max:255'],
            ['box_number.*' => 'El número de caja es 1, 2, 3…', 'note.max' => 'La nota puede tener hasta 500 letras.']);

        $saved = $this->change($photo, function (OrderBoxPhoto $p) use ($request, $data) {
            $by = $this->by($request);
            if ($p->trashed()) $this->refuse(409, 'photo_deleted', 'Esa foto está borrada. Restáurala primero.');
            $touched = [];
            $was = [$p->order_id, $p->box_number];
            if (! empty($data['order_id']) || array_key_exists('box_number', $data)) {
                $to = $this->photos->find($data['order_id'] ?? $p->order_id, lock: true) ?? $this->refuse(404, 'order_not_found', 'No encontré esa orden.');
                $boxes = $this->photos->boxesLocked($to);
                // the box is only guessed when the photo changes order without saying which: "box: null" means "no box", said on purpose
                $box = array_key_exists('box_number', $data) && $data['box_number'] === null ? null : $this->boxOf($to, $boxes, $data['box_number'] ?? null);
                if ($p->order_id !== $to->id || $p->box_number !== ($box['number'] ?? null) || $p->needs_check) {
                    $touched = [$p->order_id, $to->id];
                    $this->photos->logMove($p, 'moved', $to->id, $box, null, $by);
                    $this->photos->holdsFollow($p, $to, $box, $by);
                    if ($box && $p->was_box && $p->order_id === $to->id) $this->toldAgain($p, $to, $box);
                    if ($p->order_id !== $to->id || $p->box_number !== ($box['number'] ?? null)) $p->is_main = false;
                    $p->ofOrder($to)->fill(['box_number' => $box['number'] ?? null, 'box_label' => $box['label'] ?? null, 'was_box' => null, 'needs_check' => false]); // `box` stays: what it was when it was added
                }
            }
            if (array_key_exists('note', $data) && $data['note'] !== $p->note) $p->log('note', $by + ['was' => $p->note])->note = $data['note'];
            if (isset($data['hidden']) && (bool) $data['hidden'] !== (bool) $p->hidden_at) {
                $p->log($data['hidden'] ? 'hidden' : 'shown', $by)->fill(['hidden_at' => $data['hidden'] ? now() : null, 'hidden_why' => $data['hidden'] ? 'staff' : null]);
                $touched[] = $p->order_id;
            }
            if (isset($data['kind']) && $data['kind'] !== $p->kind) {
                $p->log('kind', $by + ['was' => $p->kind])->kind = $data['kind'];
                $touched[] = $p->order_id;
            }
            if (isset($data['main'])) {
                if ($data['main'] && $p->box_number === null) $this->refuse(422, 'no_box', 'Primero di en qué caja va esa foto.');
                if ($data['main'] && ! $this->view->canSee($p)) $this->refuse(422, 'hidden', 'El cliente no ve esa foto: no puede ser la principal.');
                if ($data['main']) {
                    foreach (OrderBoxPhoto::withTrashed()->where('order_id', $p->order_id)->where('box_number', $p->box_number)->where('is_main', true)->whereKeyNot($p->id)->get() as $old) {
                        $old->log('main_off', $by + ['now' => $p->id])->fill(['is_main' => false])->save();
                    }
                }
                if ((bool) $data['main'] !== $p->is_main) $p->log($data['main'] ? 'main' : 'main_off', $by)->is_main = (bool) $data['main'];
            }
            $p->save();
            if ($was !== [$p->order_id, $p->box_number]) {
                $this->photos->noted($p, ...[...$was, 'removed', $by]);
                $this->photos->noted($p, $p->order_id, $p->box_number, 'added', $by);
            }

            return $touched;
        });

        return response()->json(['success' => true, 'photo' => $this->view->photo($saved), 'message' => 'Listo: ' . $this->place($saved) . '.']);
    }

    /** Delete a photo. It is only hidden: the row and the file stay, and restore brings it back. */
    public function destroy(Request $request, int $photo)
    {
        $saved = $this->change($photo, function (OrderBoxPhoto $p) use ($request) {
            if ($p->trashed()) return [];
            $p->log('deleted', $this->by($request))->forceFill(['deleted_by' => $request->user()->id, 'deleted_at' => now()])->save();
            $this->photos->noted($p, $p->order_id, $p->box_number, 'removed', $this->by($request));

            return [$p->order_id];
        });

        return response()->json(['success' => true, 'photo' => $this->view->photo($saved), 'message' => 'Foto borrada. Se puede restaurar.']);
    }

    /** Bring back a deleted photo, to the box it is in now. One that was taken again comes back instead of the new one, which is deleted (undo, in one call). */
    public function restore(Request $request, int $photo)
    {
        $stayed = false;
        $saved = $this->change($photo, function (OrderBoxPhoto $p) use ($request, &$stayed) {
            if (! $p->trashed()) return [];
            if ($new = $p->replaced_by_id ? OrderBoxPhoto::withTrashed()->whereKey($p->replaced_by_id)->lockForUpdate()->first() : null) {
                for ($last = $new; $last?->replaced_by_id; ) $last = OrderBoxPhoto::withTrashed()->find($last->replaced_by_id);
                if ($last?->id !== $new->id && ! $last?->trashed()) $this->refuse(409, 'changed_again', "La foto nueva ya se cambió otra vez ({$new->replaced()['by']}). Se quedó esa.");
                $stayed = ! $this->photos->undoRetake($p, $new, $this->by($request));
            }
            $p->log('restored', $this->by($request))->forceFill(['deleted_by' => null, 'deleted_at' => null])->save();
            $this->photos->noted($p, $p->order_id, $p->box_number, 'restored', $this->by($request));

            return [$p->order_id];
        });

        return response()->json(['success' => true, 'photo' => $this->view->photo($saved), 'message' => 'Foto restaurada: ' . $this->place($saved) . '.' . ($stayed ? ' La nueva también se queda: está en una revisión o ya se puso en otra caja.' : '')]);
    }

    // ---- the order: what was said of its boxes, its message and its holds -------------------------

    /**
     * "Sí, es todo": a person says that the photos show everything that goes in the box. box_number (not needed when the order has one box, or none
     * yet), box_label and box_ref as in store(), confirmed_at? (the phone's, when it had no signal), client_id? (a resend is the same one), by_name.
     * With a key by_name is required: the assistant only passes on what a person said. Said again: the same answer.
     */
    public function confirm(Request $request, string $order)
    {
        $data = $request->validate(['box_number' => 'nullable|integer|min:1', 'box_label' => 'nullable|string|max:255', 'box_ref' => 'nullable|string|max:100', 'confirmed_at' => 'nullable|date', 'client_id' => 'nullable|string|max:100', 'by_name' => 'nullable|string|max:255'],
            ['box_number.*' => 'El número de caja es 1, 2, 3…', 'confirmed_at.*' => 'No entendí la fecha (confirmed_at).']);
        $key = $request->user()->currentAccessToken() instanceof \Laravel\Sanctum\PersonalAccessToken;
        if ($key && empty($data['by_name'])) $this->refuse(422, 'by_name_missing', 'Falta quién dijo que es todo (by_name). Solo se confirma cuando una persona lo dice.');

        [$check, $new] = DB::transaction(function () use ($request, $order, $data, $key) {
            $o = $this->photos->find($order, lock: true) ?? $this->refuse(404, 'order_not_found', 'No encontré esa orden.');
            if (! empty($data['client_id']) && $same = OrderBoxCheck::where('client_id', $data['client_id'])->first()) return [$same, false];
            $boxes = $this->photos->boxesLocked($o);
            [$box, $lost] = $this->boxAsSeen($o, $boxes, (int) $order, $data, $at = $this->time($data['confirmed_at'] ?? null));
            if ($lost || (! $box && $boxes)) $this->refuse(422, 'which_box', $lost ? 'Las cajas de esa orden cambiaron. Revisa las fotos de cada una y dilo otra vez.' : 'La orden tiene ' . count($boxes) . ' cajas: di cuál (box_number).', ['boxes_total' => count($boxes)]);
            $number = $box['number'] ?? null;
            if (OrderBoxPhoto::where('order_id', $o->id)->where('box_number', $number)->where('kind', '!=', 'packed')->doesntExist()) $this->refuse(422, 'no_photos', 'Primero faltan las fotos de lo que va en la caja.');
            if ($same = $this->photos->check($o->id, $number)) return [$same, false];
            $check = new OrderBoxCheck(['box_number' => $number, 'box_label' => $box['label'] ?? null, 'client_id' => $data['client_id'] ?? null, 'confirmed_at' => $at ?? now(), 'confirmed_by' => $request->user()->id,
                'confirmed_by_name' => $data['by_name'] ?? $request->user()->name, 'source' => $key ? 'pal' : 'app']);
            $check->ofOrder($o)->save();
            $this->photos->touch($o->id);

            return [$check, true];
        }, 3);
        $o = $this->view->load(Order::whereKey($check->order_id)->get())[0] ?? null;
        $done = $o && ($check->box_number ? ($o['boxes'][$check->box_number]['done'] ?? false) : ($o['no_box']['done'] ?? false));

        return response()->json(['success' => true, 'already' => ! $new, 'order_id' => $check->order_id, 'box_number' => $check->box_number, 'confirmed_at' => $check->confirmed_at->toIso8601String(), 'confirmed_by' => $check->confirmed_by_name,
            'done' => (bool) $done, 'order' => $o ? $this->view->card($o) : null, 'message' => ($check->box_number ? "Caja {$check->box_number}" : 'La caja') . ($done ? ' lista.' : ': falta la foto de la caja ya empacada.')], $new ? 201 : 200);
    }


    /** "No avisar al cliente": message_blocked true keeps the order's photo message from the customer, false lets it go again. */
    public function settings(Request $request, string $order)
    {
        $data = $request->validate(['message_blocked' => 'required|boolean', 'by_name' => 'nullable|string|max:255'], ['message_blocked.*' => 'Di si se avisa o no al cliente (message_blocked).']);
        $o = DB::transaction(function () use ($request, $order, $data) {
            $o = $this->photos->find($order, lock: true) ?? $this->refuse(404, 'order_not_found', 'No encontré esa orden.');
            $settings = $this->photos->settings($o->id);
            if ((bool) $settings->message_blocked_at !== (bool) $data['message_blocked']) {
                $settings->history = [...($settings->history ?? []), ['at' => now()->toIso8601String(), 'what' => $data['message_blocked'] ? 'blocked' : 'unblocked', 'by' => $request->user()->id] + $this->by($request)];
                $settings->update($data['message_blocked'] ? ['message_blocked_at' => now(), 'message_blocked_by' => $request->user()->id, 'message_blocked_by_name' => $data['by_name'] ?? $request->user()->name]
                    : ['message_blocked_at' => null, 'message_blocked_by' => null, 'message_blocked_by_name' => null]);
                // allowed again: its minutes start over, so nothing leaves at once (and Suite, who asks by time, sees it)
                if (! $data['message_blocked'] && $settings->photos_changed_at) $this->photos->touch($o->id, again: true);
            }

            return $o;
        });

        return response()->json(['success' => true, 'order' => $this->view->line($this->view->load(Order::whereKey($o->id)->get())[0]),
            'message' => $data['message_blocked'] ? 'No se le avisará al cliente.' : (config('box_photos.messages_on') ? 'Se le avisará al cliente cuando todas las cajas estén listas.' : 'Listo.')]);
    }

    /**
     * "Revisar: puede que no se pueda enviar". reason (liquidos | baterias | medicinas | alimentos | armas | falsificado | otro), photo_ids or
     * client_ids (at least one photo of this order), box_number?, note?, client_id? (a resend never opens it twice), by_name?. While it is open
     * the customer is not told about the order and does not see those photos; billing and shipping are not blocked. The team gets one mail.
     */
    public function hold(Request $request, string $order)
    {
        $reasons = implode(', ', array_map(fn ($k, $v) => "{$k} ({$v})", array_keys(OrderBoxHold::REASONS), OrderBoxHold::REASONS));
        $data = $request->validate([
            'reason' => 'required|in:' . implode(',', array_keys(OrderBoxHold::REASONS)), 'note' => 'nullable|string|max:1000', 'box_number' => 'nullable|integer|min:1', 'client_id' => 'nullable|string|max:100', 'by_name' => 'nullable|string|max:255',
            'photo_ids' => 'required_without:client_ids|array|min:1|max:50', 'photo_ids.*' => 'integer', 'client_ids' => 'required_without:photo_ids|array|min:1|max:50', 'client_ids.*' => 'string|max:100',
        ], ['reason.*' => "Falta el motivo. Puede ser: {$reasons}.", 'photo_ids.*' => 'Hace falta al menos una foto de lo que hay que revisar.', 'client_ids.*' => 'Hace falta al menos una foto de lo que hay que revisar.', 'note.max' => 'La nota puede tener hasta 1000 letras.']);
        $again = fn () => empty($data['client_id']) ? null : OrderBoxHold::where('client_id', $data['client_id'])->first();
        $answer = fn (OrderBoxHold $h, bool $new) => response()->json(['success' => true, 'hold' => $this->view->hold($h), 'already' => ! $new,
            'message' => 'Marcada para revisar' . ($h->box_number ? ": Caja {$h->box_number}" : '') . " de la orden {$h->order_number}. Una persona decide si se envía."], $new ? 201 : 200);
        if ($h = $again()) return $answer($h, false);

        try {
            $hold = DB::transaction(function () use ($request, $order, $data) {
                $o = $this->photos->find($order, lock: true) ?? $this->refuse(404, 'order_not_found', 'No encontré esa orden.');
                $boxes = $this->photos->boxesLocked($o);
                $photos = OrderBoxPhoto::where('order_id', $o->id)->where(fn ($q) => $q->whereIn('id', $data['photo_ids'] ?? [])->orWhereIn('client_id', $data['client_ids'] ?? []))->lockForUpdate()->get();
                if ($photos->isEmpty() || $photos->count() < max(count(array_unique($data['photo_ids'] ?? [])), count(array_unique($data['client_ids'] ?? [])))) {
                    $this->refuse(422, 'photo_not_found', "Alguna de esas fotos no está en la orden {$o->order_number} o está borrada.");
                }
                $in = $photos->pluck('box_number')->unique();
                $box = $this->boxOf($o, $boxes, $data['box_number'] ?? ($in->count() === 1 && isset($boxes[$in[0] ?? 0]) ? $in[0] : null));
                $hold = new OrderBoxHold(['client_id' => $data['client_id'] ?? null, 'box_number' => $box['number'] ?? null, 'box_label' => $box['label'] ?? null, 'reason' => $data['reason'], 'note' => $data['note'] ?? null,
                    'photo_ids' => $photos->pluck('id')->sort()->values()->all(), 'created_by' => $request->user()->id, 'created_by_name' => $data['by_name'] ?? $request->user()->name]);
                $hold->ofOrder($o)->save();
                foreach ($photos as $p) {
                    if ($p->hidden_why === 'hold') $p->fill(['hidden_at' => null, 'hidden_why' => null]); // it was waiting for this
                    $p->log('held', ['hold' => $hold->id] + $this->by($request))->fill(['hold_id' => $hold->id])->save();
                }
                $this->photos->touch($o->id);

                return $hold;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if ($h = $again()) return $answer($h, false);
            throw $e;
        }

        return $answer($hold->refresh(), true);
    }

    /**
     * Decide a hold (a signed-in admin only, never a key: a person decides). resolution: enviar (the customer sees its photos again and the
     * message's minutes start over) | devolver | retirado | otro (those photos stay hidden from the customer); resolution_note?. others_visible: the
     * box's other photos, which the customer sees again: a person looks whether one of them shows the same thing.
     */
    public function resolveHold(Request $request, int $hold)
    {
        if ($request->user()->currentAccessToken() instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $this->refuse(403, 'person_only', 'Eso lo decide una persona en Boxly, en la página de la orden.');
        }
        $data = $request->validate(['resolution' => 'required|in:' . implode(',', array_keys(OrderBoxHold::RESOLUTIONS)), 'resolution_note' => 'nullable|string|max:1000'],
            ['resolution.*' => 'Di qué se decidió: se envía, se devuelve, se retiró de la caja u otro.', 'resolution_note.max' => 'La nota puede tener hasta 1000 letras.']);
        $orderId = OrderBoxHold::whereKey($hold)->value('order_id') ?? $this->refuse(404, 'hold_not_found', 'No encontré esa revisión.');

        $h = DB::transaction(function () use ($request, $hold, $data, $orderId) {
            Order::whereKey($orderId)->lockForUpdate()->value('id');
            $h = OrderBoxHold::whereKey($hold)->lockForUpdate()->first();
            if ($h->resolved_at) {
                if ($h->resolution === $data['resolution']) return $h;
                $this->refuse(409, 'already_resolved', 'Eso ya se decidió: ' . OrderBoxHold::RESOLUTIONS[$h->resolution] . " ({$h->resolved_by_name}).");
            }
            $h->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id, 'resolved_by_name' => $request->user()->name] + $data);
            foreach (OrderBoxPhoto::withTrashed()->whereIn('id', $h->photo_ids)->lockForUpdate()->get() as $p) {
                // the same photo in another open hold: still held
                $other = OrderBoxHold::whereNull('resolved_at')->whereJsonContains('photo_ids', $p->id)->value('id');
                $p->hold_id = $other;
                if ($data['resolution'] !== 'enviar' && ! $p->hidden_at) $p->fill(['hidden_at' => now(), 'hidden_why' => $data['resolution']]);
                $p->log('resolved', ['hold' => $h->id, 'resolution' => $data['resolution']])->save();
                if ($p->order_id !== $h->order_id) $this->photos->touch($p->order_id);
            }
            $this->photos->touch($h->order_id);

            return $h;
        }, 3);

        $o = $data['resolution'] === 'enviar' ? null : ($this->view->load(Order::whereKey($h->order_id)->get())[0] ?? null);
        $others = $o ? collect($o['boxes'])->filter(fn ($b) => $h->box_number === null || $b['number'] === $h->box_number)->sum(fn ($b) => $b['visible']->count()) : 0;

        return response()->json(['success' => true, 'hold' => $this->view->hold($h), 'others_visible' => $others, 'message' => OrderBoxHold::RESOLUTIONS[$h->resolution] . '.'
            . ($others ? ($others === 1 ? ' La otra foto de la caja vuelve' : " Las otras {$others} fotos de la caja vuelven") . ' a verse en la cuenta del cliente: si también muestra lo que se retiró, ocúltala.' : '')]);
    }

    // ---- the customer -----------------------------------------------------------------------------

    /** The customer's own order: "Lo que va en tu caja", per box. */
    public function customer(Request $request, string $order)
    {
        $o = $this->photos->find($order);
        if (! $o) return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        if ($o->user_id !== $request->user()->id) return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        $on = (bool) config('box_photos.customer_visible');
        $data = $on ? $this->view->forCustomer($this->view->load(Order::whereKey($o->id)->get())[0]) : ['boxes_total' => 0, 'boxes' => []];

        return response()->json(['success' => true, 'visible' => $on, 'order_id' => $o->id] + $data);
    }

    // ---- the customer's WhatsApp (Suite) ------------------------------------------------------------

    /**
     * One entry per box with a photo the customer can see, of the orders whose photos last changed after `since` and up to `until` (ISO; default
     * now). Send a box once: when order_complete, told_at and message_blocked are null and ready_at (when the order's last box was finished) is 30
     * minutes old. main_photo: the packed box, unless the staff chose another. message_blocked: staff | hold | cancelled | off (messages_on is false, or
     * customers do not see the photos) | no_preview (no JPEG could be made). jpeg_url lives 48 hours.
     */
    public function updates(Request $request)
    {
        $data = $request->validate(['since' => 'required|date', 'until' => 'nullable|date']);
        $since = Carbon::parse($data['since'])->utc();
        $until = isset($data['until']) ? Carbon::parse($data['until'])->utc() : now()->utc();
        $orders = Order::whereIn('id', DB::table('order_box_photo_settings')->where('photos_changed_at', '>', $since->toDateTimeString())->where('photos_changed_at', '<=', $until->toDateTimeString())->select('order_id'))->orderBy('id')->get();

        return response()->json(['success' => true, 'data' => ['messages_on' => (bool) config('box_photos.messages_on'), 'updates' => $this->view->load($orders)->flatMap(fn ($o) => $this->view->messages($o))->values(),
            'window' => ['since' => $since->toIso8601String(), 'until' => $until->toIso8601String()]]]);
    }

    /** The customer was sent a box's photo: {order_id, box_number, photo_id, channel, message_id, sent_at}. Once per box; sending it again answers the same. */
    public function told(Request $request)
    {
        $data = $request->validate(['order_id' => 'required|integer', 'box_number' => 'required|integer|min:1', 'photo_id' => 'nullable|integer', 'channel' => 'nullable|string|max:30', 'message_id' => 'nullable|string|max:255', 'sent_at' => 'nullable|date']);
        [$row, $new] = DB::transaction(function () use ($data) {
            $o = $this->photos->find($data['order_id'], lock: true) ?? $this->refuse(404, 'order_not_found', 'No encontré esa orden.');
            $boxes = $this->photos->boxesLocked($o);
            if (! empty($data['message_id']) && $row = OrderBoxPhotoUpdate::where('message_id', $data['message_id'])->first()) {
                return [$row, false];
            }
            $number = $data['box_number'];
            // the order was billed again (or merged) between reading and sending: the box is where its photo went by itself
            $photo = empty($data['photo_id']) ? null : OrderBoxPhoto::withTrashed()->where('order_id', $o->id)->find($data['photo_id']);
            $last = collect($photo?->history ?? [])->whereIn('what', ['moved', 'rebilled', 'edited', 'cleared', 'merged'])->last();
            if ($photo && $last && $last['what'] !== 'moved' && ($last['from']['box'] ?? null) === $number) $number = $photo->box_number;
            $box = $number === null ? null : ($boxes[$number] ?? null);
            if (! $box && ! $photo) $this->boxOf($o, $boxes, $data['box_number']);
            if ($box && $row = OrderBoxPhotoUpdate::where('order_id', $o->id)->where('box_number', $number)->where('customer_id', $o->user_id)->first()) {
                return [$row, false];
            }
            // it did go out: recorded also when its box is waiting for a person, with the box it had
            $row = new OrderBoxPhotoUpdate(['box_number' => $box['number'] ?? null, 'box_label' => $box['label'] ?? $photo?->box_label, 'was_box' => $box ? null : $photo?->was_box, 'photo_id' => $data['photo_id'] ?? null,
                'channel' => $data['channel'] ?? null, 'message_id' => $data['message_id'] ?? null, 'sent_at' => isset($data['sent_at']) ? Carbon::parse($data['sent_at'])->utc() : now()]);
            $row->ofOrder($o)->save();

            return [$row, true];
        }, 3);

        return response()->json(['success' => true, 'data' => ['order_id' => $row->order_id, 'box_number' => $row->box_number, 'photo_id' => $row->photo_id, 'channel' => $row->channel, 'message_id' => $row->message_id,
            'told_at' => $row->sent_at->toIso8601String()], 'already' => ! $new], $new ? 201 : 200);
    }

    // ---- inside -----------------------------------------------------------------------------------

    private function refuse(int $status, string $code, string $message, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['success' => false, 'code' => $code, 'message' => $message] + $extra, $status));
    }

    /** The box with this number; without a number the only one there is, or none. */
    private function boxOf(Order $order, array $boxes, ?int $number): ?array
    {
        if ($number === null) {
            return count($boxes) === 1 ? reset($boxes) : null;
        }
        if (isset($boxes[$number])) {
            return $boxes[$number];
        }
        $n = count($boxes);
        $this->refuse(422, 'box_not_found', $n === 0 ? "La orden {$order->order_number} todavía no tiene cajas registradas. Guarda la foto sin número de caja y después se le pone."
            : "La orden {$order->order_number} tiene {$n} " . ($n === 1 ? 'caja' : 'cajas') . " y no hay Caja {$number}: " . implode('; ', array_map(fn ($b) => "Caja {$b['number']}, {$b['label']}", $boxes)) . '.', ['boxes_total' => $n]);
    }

    /**
     * The box a new photo goes in. The phone may have taken it before the order changed: BoxMatch::late.
     *
     * @return array{0: ?array, 1: ?array, 2: bool} the box, or what it was, and whether a person has to look
     */
    private function boxAsSeen(Order $order, array $boxes, int $asked, array $data, ?Carbon $taken): array
    {
        $number = isset($data['box_number']) ? (int) $data['box_number'] : null;
        $label = $data['box_label'] ?? null;
        $merged = $asked !== $order->id; // taken for an order that became part of this one: its box 1, or its only box, is not this one's
        if ($number === null) return $merged && $boxes ? [null, null, true] : [$this->boxOf($order, $boxes, null), null, false];
        if (! $merged && ! $label) return [$this->boxOf($order, $boxes, $number), null, false];
        if (! $merged && $boxes) {
            $changed = $taken && ($at = OrderBox::where('order_id', $order->id)->max('created_at')) && Carbon::parse($at, 'UTC')->isAfter($taken);
            if ($now = BoxMatch::late($boxes, $number, $label, $data['box_ref'] ?? null, $changed)) return [$boxes[$now], null, false];
        }

        // `waiting`: the bill was cancelled; it finds its box when the order is billed again, like the photos that were already here
        return [null, ['key' => "{$asked}:{$number}", 'number' => $number, 'label' => $label, 'waiting' => ! $boxes,
            'order_number' => $merged ? DB::table('order_merges')->where('order_id', $asked)->value('order_number') : $order->order_number], true];
    }

    /** The photo a new one is taken instead of ("volver a tomar"). Null: it never got here, so there is nothing to replace. */
    private function toReplace(string $id, int $asked, Order $order): ?OrderBoxPhoto
    {
        $old = OrderBoxPhoto::withTrashed()->where(ctype_digit($id) ? 'id' : 'client_id', $id)->first();
        if (! $old) return ctype_digit($id) ? $this->refuse(422, 'photo_not_found', 'No encontré la foto que se quiere cambiar.') : null;
        // somebody moved it to another order while the camera was open: the new one goes with it
        $here = [$asked, $order->id];
        if (! in_array($old->order_id, $here, true) && ! collect($old->history)->contains(fn ($h) => in_array($h['from']['order_id'] ?? null, $here, true))) {
            $this->refuse(422, 'photo_of_another_order', "Esa foto es de otra orden ({$old->order_number}). Ábrela ahí para volver a tomarla.");
        }

        return $old;
    }

    /** The box of the photo that is taken again, as boxAsSeen says it: where that one is now, also when it waits to be checked. */
    private function boxOfOld(OrderBoxPhoto $old, array $boxes): array
    {
        $box = $boxes[$old->box_number ?? 0] ?? null;

        return [$box, $box ? null : $old->was_box, ! $box && ($old->needs_check || $old->box_number !== null)];
    }

    /** What happened to the photo this one was taken instead of, in one line. */
    private function retakeWords(OrderBoxPhoto $p): string
    {
        return match ($p->retake()['kept'] ?? null) {
            'proof' => ' La anterior está en una revisión (No se puede enviar), así que también se queda.',
            'replaced' => ' La anterior ya la había cambiado otra persona: se guardaron las dos nuevas.',
            'deleted' => ' La anterior ya estaba borrada: esta se guardó en la caja.',
            default => '',
        };
    }

    /** A person said which box a photo that had lost its box is in: if the customer was already told about that lost box, the mark goes there too. */
    private function toldAgain(OrderBoxPhoto $photo, Order $order, array $box): void
    {
        foreach (OrderBoxPhotoUpdate::where('order_id', $order->id)->whereNull('box_number')->get() as $mark) {
            if (($mark->was_box['key'] ?? null) !== $photo->was_box['key']) continue;
            if (OrderBoxPhotoUpdate::where('order_id', $order->id)->where('box_number', $box['number'])->exists()) return;
            $mark->update(['box_number' => $box['number'], 'box_label' => $box['label'], 'was_box' => null]);
        }
    }

    /** Runs $do on the photo with its order held; $do returns the orders whose photos the customer would see change. */
    private function change(int $id, \Closure $do): OrderBoxPhoto
    {
        $orderId = OrderBoxPhoto::withTrashed()->whereKey($id)->value('order_id') ?? $this->refuse(404, 'photo_not_found', 'No encontré esa foto.');
        // always the lower id first: two people moving photos between the same two orders do not block each other
        $hold = collect([$orderId, $this->photos->find(request()->input('order_id'))?->id])->filter()->unique()->sort();

        return DB::transaction(function () use ($id, $do, $orderId, $hold) {
            foreach ($hold as $o) Order::whereKey($o)->lockForUpdate()->value('id');
            $photo = OrderBoxPhoto::withTrashed()->whereKey($id)->lockForUpdate()->first();
            if ($photo->order_id !== $orderId) $this->refuse(409, 'changed', 'La foto acaba de cambiar de orden. Intenta de nuevo.');
            foreach (array_unique($do($photo)) as $order) $this->photos->touch($order);

            return $photo;
        }, 3);
    }

    /** The answer for a client_id that is already saved: the photo as it is now, never changed by this. */
    private function sameClientId(string $clientId, Request $request, bool $heal = false)
    {
        if (! $p = OrderBoxPhoto::withTrashed()->where('client_id', $clientId)->first()) {
            return null;
        }
        $file = $request->file('file');
        $other = $file && $file->isValid() && hash_file('sha256', $file->getRealPath()) !== $p->sha256;
        if ($heal && $file && $file->isValid() && ! $other) $this->fileAgain($p, $file->getRealPath());
        $state = $p->trashed() ? ', borrada' : ($p->hidden_at ? ', oculta para el cliente' : '');

        return response()->json(['success' => true, 'photo' => $this->view->photo($p), 'already' => true, 'different_file' => $other,
            'message' => 'Esa foto ya estaba guardada: ' . $this->place($p) . $state . '.' . $this->retakeWords($p) . ($other ? ' OJO: ahora llegó otra foto con el mismo identificador y NO se guardó. Mándala de nuevo como una foto nueva.' : '')]);
    }

    /** The phone drops its copy after this answer: the original has to be in the storage. When it is not (it got lost on the way), here it is again. */
    private function fileAgain(OrderBoxPhoto $p, string $file): void
    {
        try {
            if (Storage::disk('spaces')->exists($p->path)) return;
        } catch (\Throwable $e) {
            $this->refuse(503, 'storage_down', 'No se pudo comprobar la foto. Se intenta de nuevo sola.'); // the phone keeps it and asks again
        }
        BoxPhotoImages::put($p->path, fopen($file, 'rb'), $p->mime) || $this->refuse(500, 'not_saved', 'No se pudo guardar la foto. Intenta de nuevo.');
        if ($p->display_path && ! Storage::disk('spaces')->exists($p->display_path)) $p->forceFill(['display_path' => null, 'thumb_path' => null, 'copies_tried' => 0])->save(); // made again from the original
    }

    /** "Caja 2 (Large 66x40x38) de la orden 26ABC, Ana López" */
    private function place(OrderBoxPhoto $p): string
    {
        return ($p->box_number ? "Caja {$p->box_number} ({$p->box_label})" : 'sin caja asignada' . ($p->wasBoxWords() ? " (estaba en {$p->wasBoxWords()})" : ',')) . " de la orden {$p->order_number}" . ($p->customer_name ? ", {$p->customer_name}" : '');
    }

    /** @return array{0: \Illuminate\Http\UploadedFile, 1: string} the file and what it really is */
    private function photoFile(Request $request): array
    {
        $file = $request->file('file');
        $sent = is_array($file) ? null : $file;
        if (! $sent) $this->refuse(422, 'file_missing', 'Falta la foto (una por envío).');
        $big = 'La foto pesa más de ' . self::MAX_MB . ' MB. Mándala más ligera.';
        if (! $sent->isValid()) {
            if (in_array($sent->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) $this->refuse(422, 'too_big', $big);
            $this->refuse(408, 'cut_off', 'La foto no llegó completa. Intenta de nuevo.'); // 408: the phone sends it again by itself
        }
        $mime = BoxPhotoImages::mime($sent->getRealPath());
        if ($mime === 'video' || (! $mime && str_starts_with((string) $sent->getMimeType(), 'video/'))) $this->refuse(422, 'video', 'Por ahora solo se guardan fotos, no videos. Toma una foto de lo que va en la caja.');
        if (! $mime) $this->refuse(422, 'not_a_photo', 'Ese archivo no es una foto que podamos guardar. Sirven JPG, PNG, WebP y HEIC (la del iPhone).');
        if ($sent->getSize() > self::MAX_MB * 1024 * 1024) $this->refuse(422, 'too_big', $big);

        return [$sent, $mime];
    }

    /** The phone's own JPEG of a HEIC. Not a reason to refuse the photo when it is not usable. */
    private function preview(Request $request): ?string
    {
        $f = $request->file('preview');

        return $f && ! is_array($f) && $f->isValid() && $f->getSize() <= self::MAX_MB * 1024 * 1024 && BoxPhotoImages::mime($f->getRealPath()) === 'image/jpeg' ? $f->getRealPath() : null;
    }

    /** When it was taken, in UTC. Without a zone it is Tijuana's clock. A time in the future is a phone with the wrong date: unknown. */
    private function time(?string $at): ?Carbon
    {
        if (! $at) return null;
        $t = Carbon::parse($at, BoxPhotoView::TZ)->utc();

        return $t->isAfter(now()->addMinutes(10)) ? null : $t;
    }

    /** Who did it, for the history, when several people share a key. */
    private function by(Request $request): array
    {
        $name = $request->input('by_name') ?: $request->user()->name;

        return $name ? ['by_name' => mb_substr((string) $name, 0, 255)] : [];
    }
}
