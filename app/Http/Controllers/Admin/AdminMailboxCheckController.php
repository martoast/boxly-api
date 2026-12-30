<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LabelScan;
use App\Models\MailboxPickup;
use App\Models\MailboxResolution;
use App\Models\MailboxVisit;
use App\Models\User;
use App\Services\MailboxAlerts;
use App\Services\MailboxNoticeStore;
use App\Services\MailboxNoticeText;
use App\Services\MailboxReconciler;
use App\Services\MailboxVisits;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * PO box check ("Cuadre del buzón", 2026-12-28): the packages the PO box announced and charged against the ones San Diego
 * scanned, one chapter per pickup. The rules live in App\Services\MailboxReconciler. Mounted under /admin and /employee; the
 * PO box is San Diego's, so a Tijuana employee is refused (unless he oversees both).
 */
class AdminMailboxCheckController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [function (Request $request, \Closure $next) {
            $user = $request->user();
            abort_unless(in_array($user->onlyWarehouse(), [null, User::LOCATION_SAN_DIEGO], true), 403, 'The PO box check belongs to San Diego.');

            return $next($request);
        }];
    }

    /**
     * PO box check, one chapter per pickup, newest first: packages announced (WhatsApp), charged (receipt) and scanned, with a
     * level (red | amber | ok | pending | no_data). `open` is what waits for the next pickup; `unresolved` counts the last 60
     * days (charged_gap: packages charged and not scanned). Query: limit (default 20), before (ISO; pass next_before).
     */
    public function index(Request $request, MailboxReconciler $check)
    {
        $data = $request->validate(['limit' => 'nullable|integer|min:1|max:50', 'before' => 'nullable|date']);

        return response()->json($check->index((int) ($data['limit'] ?? 20), isset($data['before']) ? Carbon::parse($data['before'])->getTimestamp() : null));
    }

    /** One chapter of the PO box check with every package in it. key: "open", or a chapter's key ("s123", "p45"). */
    public function show(Request $request, string $key, MailboxReconciler $check)
    {
        $data = $check->show($key) ?? abort(404, 'No such chapter.');
        if ($request->user()->onlyWarehouse()) {
            // San Diego sees that a package got to Tijuana, not whose it is: the name is on the label's photo
            foreach ($data['rows'] as &$row) if ($row['tijuana']) $row['image_url'] = null;
        }

        return response()->json($data);
    }

    /**
     * San Diego in one look, for who oversees it: `visits` going on now, `waiting` at the PO box, `missing` (each with the notice it is of) with
     * `missing_more` that have no number, and the `last` pickups in a line each. No charges and no amounts.
     */
    public function overview(Request $request, MailboxReconciler $check, MailboxVisits $visits)
    {
        [$mine, $others] = MailboxVisits::ready() ? $visits->open($request->user()) : [null, []];
        $visit = fn (MailboxVisit $v) => ['mine' => $v->id === $mine?->id] + array_diff_key($visits->show($v), ['paid' => 1]);

        return response()->json(['enabled' => MailboxVisits::ready() && MailboxVisits::enabled($request->user()),
            'visits' => array_map($visit, array_values(array_filter([$mine, ...$others])))] + $check->overview(array_filter([$mine?->id, ...array_column($others, 'id')])));
    }

    /** Every unresolved package of the last 60 days: announced and not scanned, scanned and not announced, or to confirm. */
    public function flags(MailboxReconciler $check)
    {
        return response()->json(['rows' => $check->flags()]);
    }

    /** Register a visit to the PO box: when, and what the receipt charged (1 USD per package). */
    public function storePickup(Request $request)
    {
        $data = $request->validate([
            'picked_up_at'         => 'required|date|before_or_equal:+10 minutes',
            'charged_count'        => 'nullable|integer|min:0|max:5000',
            'charged_amount_cents' => 'nullable|integer|min:0|max:100000000',
            'note'                 => 'nullable|string|max:2000',
            'gap_settled'          => 'nullable|integer|min:0|max:5000',
            'gap_note'             => 'nullable|string|max:2000',
        ]);
        abort_if(! empty($data['gap_settled']) && trim($data['gap_note'] ?? '') === '', 422, 'Say why in gap_note.');
        $data['picked_up_at'] = Carbon::parse($data['picked_up_at'])->utc();
        $pickup = MailboxPickup::create($data + ['source' => 'manual', 'created_by' => $request->user()->id]);
        (new MailboxVisits())->link($pickup);

        return response()->json(['pickup' => $this->pickup($pickup)], 201);
    }

    /**
     * Correct a registered visit to the PO box; only the fields sent change. gap_settled (with gap_note) says how many packages were
     * charged and not scanned for a known reason: that many leave the flag, a larger gap raises it again.
     */
    public function updatePickup(Request $request, MailboxPickup $pickup)
    {
        $data = $request->validate([
            'picked_up_at'         => 'sometimes|required|date|before_or_equal:+10 minutes',
            'charged_count'        => 'nullable|integer|min:0|max:5000',
            'charged_amount_cents' => 'nullable|integer|min:0|max:100000000',
            'note'                 => 'nullable|string|max:2000',
            'gap_settled'          => 'nullable|integer|min:0|max:5000',
            'gap_note'             => 'nullable|string|max:2000',
        ]);
        abort_if(! empty($data['gap_settled']) && trim($data['gap_note'] ?? '') === '', 422, 'Say why in gap_note.');
        if (isset($data['picked_up_at'])) {
            $data['picked_up_at'] = Carbon::parse($data['picked_up_at'])->utc();
        }
        $pickup->update($data);
        (new MailboxVisits())->link($pickup);

        return response()->json(['pickup' => $this->pickup($pickup)]);
    }

    /** Delete a registered visit to the PO box. */
    public function destroyPickup(MailboxPickup $pickup)
    {
        $pickup->delete();

        return response()->json(['deleted' => true]);
    }

    /** Settle one row: say why it differs. On a notice OR on a scan (exactly one); settling it again replaces the reason. */
    public function storeResolution(Request $request)
    {
        $data = $request->validate([
            'notice_id'     => 'nullable|integer|required_without:label_scan_id|exists:mailbox_notices,id',
            'label_scan_id' => ['nullable', 'integer', Rule::exists(LabelScan::class, 'id')->where('location', User::LOCATION_SAN_DIEGO)],
            'reason'        => ['required', Rule::in(MailboxResolution::REASONS)],
            'note'          => 'nullable|string|max:2000',
        ]);
        abort_if(isset($data['notice_id'], $data['label_scan_id']), 422, 'Give a notice_id or a label_scan_id, not both.');

        $resolution = MailboxResolution::updateOrCreate(
            isset($data['notice_id']) ? ['notice_id' => $data['notice_id']] : ['label_scan_id' => $data['label_scan_id']],
            ['reason' => $data['reason'], 'note' => $data['note'] ?? null, 'created_by' => $request->user()->id],
        );

        $resolution->touch(); // said again, now: a pair is only confirmed by what was said after both were here

        return response()->json(['resolution' => ['id' => $resolution->id, 'reason' => $resolution->reason, 'note' => $resolution->note,
            'by' => $request->user()->name, 'at' => $resolution->updated_at->toIso8601ZuluString()]], 201);
    }

    /** Undo a settled row: it counts as a difference again. */
    public function destroyResolution(MailboxResolution $resolution)
    {
        $resolution->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Read a WhatsApp "Export chat" .txt of the PO box's chat. Only the PO box's own messages count, and a person says whose they
     * are: dry_run=1 saves nothing and suggests one (`sender`, `sender_known` when it is the PO box we have on file; `senders` lists
     * all), saving needs `sender`. The blank notices Suite saved are filled in; a message without one is a new notice. `left_blank`:
     * blank notices of those dates that stay blank; `warning` when the file seems to be of another time zone. tz: the phone's zone
     * (default America/Los_Angeles).
     */
    public function import(Request $request)
    {
        $dryRun = $request->boolean('dry_run');
        $data = $request->validate([
            'file'    => 'required|file|max:20480',
            'tz'      => 'nullable|timezone',
            'sender'  => [$dryRun ? 'nullable' : 'required', 'string', 'max:200'],
            'dry_run' => 'nullable|boolean',
        ]);
        $txt = (string) file_get_contents($request->file('file')->getRealPath());
        abort_if(str_starts_with($txt, "PK\x03\x04"), 422, 'This is a .zip: open it and upload the .txt inside.');
        $messages = MailboxNoticeText::parseExport($txt, $data['tz'] ?? 'America/Los_Angeles');
        abort_if(! $messages, 422, 'No WhatsApp messages found in this file.');

        $senders = [];
        foreach ($messages as &$m) {
            $m['numbers'] = MailboxNoticeText::trackingNumbers((string) $m['text']);
            $senders[$m['sender']] ??= ['name' => (string) $m['sender'], 'messages' => 0, 'tracking_numbers' => 0, 'known' => $this->isPoBox((string) $m['sender'])];
            $senders[$m['sender']]['messages']++;
            $senders[$m['sender']]['tracking_numbers'] += count($m['numbers']);
        }
        unset($m);
        // the PO box we have on file, else a guess: who wrote the most tracking numbers
        usort($senders, fn ($a, $b) => [$b['known'], $b['tracking_numbers'], $b['messages']] <=> [$a['known'], $a['tracking_numbers'], $a['messages']]);
        $sender = $data['sender'] ?? $senders[0]['name'];
        $theirs = array_values(array_filter($messages, fn ($m) => (string) $m['sender'] === $sender));
        abort_if(! $theirs, 422, 'Nobody with that name wrote in this chat.');

        $saved = (new MailboxNoticeStore())->save('import', array_map(fn ($m) => ['id' => $m['external_id'], 'at' => $m['received_at'],
            'text' => $m['text'], 'numbers' => $m['numbers']], $theirs), $dryRun);

        return response()->json([
            'messages'         => count($theirs),
            'created'          => $saved['created'],
            'updated'          => $saved['updated'],
            'filled'           => $saved['filled'],
            'left_blank'       => $saved['left_blank'],
            'reopened'         => $saved['reopened'],
            'without_tracking' => count(array_filter($theirs, fn ($m) => ! $m['numbers'])),
            'warning'          => $saved['shift_hours'] === null ? null : ['code' => 'time_zone', 'shift_hours' => $saved['shift_hours'],
                'message' => sprintf('This file seems to be of another time zone: moved by %+d h its messages fall on the blank notices.', $saved['shift_hours'])],
            'sender'           => $sender,
            'sender_known'     => $this->isPoBox($sender),
            'senders'          => $senders,
        ] + ($dryRun ? ['dry_run' => true, 'sample' => $saved['sample']] : []));
    }

    /** config mailbox.senders: by contact name, or by phone when the chat shows the number. */
    private function isPoBox(string $sender): bool
    {
        $digits = fn (string $s) => preg_match('/^[\d\s()+.-]+$/', $s) ? substr(preg_replace('/\D/', '', $s), -10) : '';
        foreach (config('mailbox.senders', []) as $known) {
            if (mb_strtolower($known) === mb_strtolower($sender) || (strlen($digits($known)) === 10 && $digits($known) === $digits($sender))) return true;
        }

        return false;
    }

    /**
     * Suite posts the PO box's WhatsApp messages here (a token with only the 'mailbox:ingest' ability, or an admin). Safe to
     * repeat: a message already here is only filled in where it was blank. The numbers are read from the text; tracking_numbers only
     * counts while there is none, and only what is surely a carrier's. created / updated count packages (rows).
     */
    public function ingest(Request $request)
    {
        $data = $request->validate([
            'messages'                      => 'required|array|min:1|max:500',
            'messages.*.message_id'         => 'required|string|max:180',
            'messages.*.received_at'        => 'required|date',
            'messages.*.text'               => 'nullable|string|max:10000',
            'messages.*.media_url'          => 'nullable|string|max:2048',
            'messages.*.raw_type'           => 'nullable|string|max:40',
            'messages.*.tracking_numbers'   => 'nullable|array|max:50',
            'messages.*.tracking_numbers.*' => 'string|max:100',
        ]);
        $saved = (new MailboxNoticeStore())->save('whatsapp', array_map(function ($m) {
            $text = trim($m['text'] ?? '') === '' ? null : $m['text'];

            return [
                'id' => $m['message_id'], 'at' => Carbon::parse($m['received_at'])->utc(), 'text' => $text,
                'media_url' => $m['media_url'] ?? null, 'raw_type' => $m['raw_type'] ?? null,
                'numbers' => $text !== null ? MailboxNoticeText::trackingNumbers($text) : $this->sureNumbers($m['tracking_numbers'] ?? []),
            ];
        }, $data['messages']));

        return response()->json(['created' => $saved['created'], 'updated' => $saved['updated']]);
    }

    /**
     * Suite posts the PO box's emailed Square receipts here (Alex 2026-12-28: "its 42 packages because its 1$ flat fee per package").
     * package_fee_cents is the "Pkg Fee" line alone, never the total (rent and supplies are other lines). Each receipt is one visit;
     * repeating one never doubles it, and what a person wrote on it stays. A visit someone already registered by hand is the same one
     * when it is within 3 h, or within 18 h with the same count: the receipt's time and count replace what was typed.
     */
    public function ingestReceipts(Request $request)
    {
        $data = $request->validate([
            'receipts'                     => 'required|array|min:1|max:500',
            'receipts.*.receipt_id'        => 'required|string|max:100',
            'receipts.*.paid_at'           => 'required|date|before_or_equal:+10 minutes',
            'receipts.*.package_fee_cents' => 'required|integer|min:0|max:500000',
            'receipts.*.total_cents'       => 'nullable|integer|min:0|max:100000000',
            'receipts.*.currency'          => 'nullable|in:USD',
        ]);
        $done = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'skipped_ids' => []];
        \Illuminate\Support\Facades\DB::transaction(function () use ($data, &$done) {
            foreach ($data['receipts'] as $r) {
                $fee = (int) $r['package_fee_cents'];
                $id = 'square:' . $r['receipt_id']; // Square's ids are case sensitive; the column may not be
                $id .= '#' . substr(md5($r['receipt_id']), 0, 6);
                $at = Carbon::parse($r['paid_at'])->utc();
                $pickup = MailboxPickup::where('external_id', $id)->first();
                if (! $pickup && $fee === 0) { $done['skipped']++; $done['skipped_ids'][] = $r['receipt_id']; continue; } // a receipt for something else (the box's rent)
                $count = $fee % 100 === 0 ? intdiv($fee, 100) : null; // not whole dollars: keep the amount, a person looks
                $pickup ??= MailboxPickup::where('source', 'manual')->whereNull('external_id')
                    ->whereBetween('picked_up_at', [$at->copy()->subHours(18), $at->copy()->addHours(18)])->get()
                    ->filter(fn ($p) => abs($p->picked_up_at->diffInMinutes($at)) <= 180 || ($count !== null && $p->charged_count === $count))
                    ->sortBy(fn ($p) => abs($p->picked_up_at->diffInMinutes($at)))->first();
                $new = ! $pickup;
                $pickup ??= new MailboxPickup();
                $pickup->fill(['external_id' => $id, 'source' => 'receipt', 'picked_up_at' => $at, 'charged_count' => $count, 'charged_amount_cents' => $fee, 'currency' => 'USD']);
                $done[$new ? 'created' : ($pickup->isDirty() ? 'updated' : 'unchanged')]++;
                $pickup->save();
                (new MailboxVisits())->link($pickup);
            }
        });

        return response()->json($done);
    }

    /**
     * The reader on WhatsApp Web posts the PO box's notices with their words (Alex 2026-12-29: Meta gives Suite the same messages
     * without them). Each fills in the blank notice Suite saved of it, or is there first and takes Suite's id when that one comes:
     * always one package. Its moment is the "Date Received" it says, San Diego time, to the second. Safe to send the last ones again
     * every time. What is not a package notice (an autoreply, a person writing) is skipped, never counted.
     */
    public function ingestWeb(Request $request)
    {
        $data = $request->validate([
            'messages'               => 'required|array|min:1|max:200',
            'messages.*.message_id'  => 'required|string|max:150',
            'messages.*.text'        => 'required|string|max:10000',
        ]);
        $messages = $skipped = [];
        foreach ($data['messages'] as $m) {
            $text = str_replace(["\u{202f}", "\u{a0}", "\u{200e}", "\u{200f}"], [' ', ' ', '', ''], $m['text']);
            $at = preg_match('/Date Received:\s*([A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2}:\d{2} [AP]M)/', $text, $d)
                ? Carbon::createFromFormat('M j, Y g:i:s A', $d[1], 'America/Los_Angeles')->utc() : null;
            if (! $at || ! str_contains($text, 'Tracking Number:') || $at->gt(now()->addMinutes(10))) {
                $skipped[] = $m['message_id'];
                continue;
            }
            $messages[] = ['id' => MailboxNoticeStore::WEB . $m['message_id'], 'at' => $at, 'text' => trim($m['text']), 'numbers' => MailboxNoticeText::trackingNumbers($text)];
        }
        if ($messages) \App\Services\MailboxAlerts::readerStarted();
        $saved = $messages ? (new MailboxNoticeStore())->save('import', $messages, web: true) : ['created' => 0, 'updated' => 0, 'filled' => 0];

        return response()->json(['created' => $saved['created'], 'updated' => $saved['updated'], 'filled' => $saved['filled'], 'skipped_ids' => $skipped]);
    }

    /** Of the numbers Suite picked out without the words: 12, 15 or 20 bare digits may be anything, and an unknown format too. */
    private function sureNumbers(array $candidates): array
    {
        $candidates = array_filter($candidates, fn ($t) => ! preg_match('/^(?:\d{12}|\d{15}|\d{20})$/', preg_replace('/[^0-9A-Za-z]/', '', $t)));

        return array_values(array_filter(array_map(fn ($t) => MailboxNoticeText::trackingNumbers($t)[0] ?? null, $candidates)));
    }

    // ---- the guided pickup (App\Services\MailboxVisits) --------------------------------------------

    /**
     * The guided pickup, all its first screen needs: `enabled` (the setting is on for this person: it is their start page), `visit` (the one
     * they are in, with the step to come back to and `to_ask`, their labels nobody said whose they are), `others` (open ones of other
     * people: "Mau is already on it. Join?", and the admin's live card) and `waiting` {state: some | none | stopped, count, numbers}: how
     * many packages to ask for; null once scanning. Query: waiting=0 leaves it out (for asking every few seconds).
     */
    public function visit(Request $request, MailboxVisits $visits, MailboxReconciler $check)
    {
        $user = $request->user();
        if (! MailboxVisits::ready()) return response()->json(['enabled' => false, 'visit' => null, 'others' => [], 'waiting' => null]);
        [$mine, $others] = $visits->open($user);

        return response()->json([
            'enabled' => MailboxVisits::enabled($user),
            'visit'   => $mine ? $visits->show($mine, $user) : null,
            'others'  => array_map(fn ($v) => $visits->show($v), $others),
            'waiting' => $request->input('waiting') === '0' || $mine?->scanning_at ? null : $check->waiting(),
        ]);
    }

    /**
     * Start a pickup. The number to ask for is counted now (`visit.expected`; null when the notices stopped). Already in one: that one comes
     * back. Somebody else in one: 409 with `others`; send join=<id> to do it together, or alone=1 for another one.
     */
    public function startVisit(Request $request, MailboxVisits $visits, MailboxReconciler $check)
    {
        $data = $request->validate(['join' => 'nullable|integer', 'alone' => 'nullable|boolean']);
        $user = $request->user();
        abort_unless(MailboxVisits::ready(), 503, 'Not ready yet. Try again in a minute.');
        [$mine, $others] = $visits->open($user);
        $join = $data['join'] ?? null;
        $alone = (bool) ($data['alone'] ?? false);
        if (! $mine) {
            abort_unless(MailboxVisits::enabled($user), 403, 'The guided pickup is off.');
            // the number takes a moment: only when there is one to start
            $new = ! $join && (! $others || $alone);
            $mine = $visits->start($user, $new ? $check->waiting()['count'] : null, $join, $alone);
        }
        if (! $mine) return response()->json(['message' => 'Somebody is already on it.', 'others' => array_map(fn ($v) => $visits->show($v), $visits->open($user)[1])], 409);

        return response()->json(['visit' => $visits->show($mine, $user)], $mine->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * One step of a pickup, saved as it happens: counted (how many he has), clerk_answer (all | rest_given | not_there), scanning=1 (the
     * camera is on). Can be repeated; once scanning, what was answered stays, unless recount=1 says he corrected it himself.
     */
    public function stepVisit(Request $request, MailboxVisit $visit, MailboxVisits $visits)
    {
        $this->mine($request, $visit);

        return response()->json(['visit' => $visits->show($visits->step($visit, $request->validate(self::STEP)), $request->user())]);
    }

    /**
     * The pickup is over. What was counted and not scanned is `left_count` (result left | complete), and the team is told at once.
     * pending: labels still waiting on the phone for a signal, not missing. cancel=1: started by mistake, nothing is recorded or told.
     * Repeating it changes nothing.
     */
    public function finishVisit(Request $request, MailboxVisit $visit, MailboxVisits $visits)
    {
        $this->mine($request, $visit);
        $data = $request->validate(self::STEP + ['pending' => 'nullable|integer|min:0|max:5000', 'cancel' => 'nullable|boolean']);
        if (! empty($data['cancel'])) return response()->json(['visit' => $visits->show($visits->cancel($visit, $request->user()), $request->user())]);
        $wasOpen = ! $visit->finished_at;
        $visit = $visits->finish($visit, $data, (int) ($data['pending'] ?? 0));
        if ($wasOpen && $visits->tells($visit)) {
            // after the answer: he does not wait for a mail. If it fails, the command says it within 10 minutes
            \Illuminate\Support\defer(function () {
                try {
                    app(MailboxAlerts::class)->tellNow();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('mailbox visit: the alert waits for the command', ['error' => $e->getMessage()]);
                }
            });
        }

        return response()->json(['visit' => $visits->show($visit, $request->user())]);
    }

    private const STEP = ['counted' => 'nullable|integer|min:0|max:5000', 'clerk_answer' => 'nullable|in:all,rest_given,not_there', 'scanning' => 'nullable|boolean', 'recount' => 'nullable|boolean'];

    /** A pickup is of the people in it; an admin can close any. */
    private function mine(Request $request, MailboxVisit $visit): void
    {
        abort_unless($request->user()->isAdmin() || in_array($request->user()->id, $visit->people, true), 403, 'Join this pickup first.');
    }

    private function pickup(MailboxPickup $p): array
    {
        return ['id' => $p->id, 'picked_up_at' => $p->picked_up_at->toIso8601ZuluString(), 'charged_count' => $p->charged_count,
            'charged_amount_cents' => $p->charged_amount_cents, 'gap_settled' => $p->gap_settled, 'gap_note' => $p->gap_note, 'note' => $p->note, 'source' => $p->source];
    }
}
