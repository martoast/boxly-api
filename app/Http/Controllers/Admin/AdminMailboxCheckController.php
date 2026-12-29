<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LabelScan;
use App\Models\MailboxPickup;
use App\Models\MailboxResolution;
use App\Models\User;
use App\Services\MailboxNoticeStore;
use App\Services\MailboxNoticeText;
use App\Services\MailboxReconciler;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * PO box check ("Cuadre del buzón", 2026-12-28): the packages the PO box announced and charged against the ones San Diego
 * scanned, one chapter per pickup. The rules live in App\Services\MailboxReconciler. Mounted under /admin and /employee; the
 * PO box is San Diego's, so a Tijuana employee is refused.
 */
class AdminMailboxCheckController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [function (Request $request, \Closure $next) {
            $user = $request->user();
            abort_if($user->isWarehouseEmployee() && $user->warehouseLocation() !== User::LOCATION_SAN_DIEGO, 403, 'The PO box check belongs to San Diego.');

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
    public function show(string $key, MailboxReconciler $check)
    {
        return response()->json($check->show($key) ?? abort(404, 'No such chapter.'));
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
        ]);
        $data['picked_up_at'] = Carbon::parse($data['picked_up_at'])->utc();
        $pickup = MailboxPickup::create($data + ['source' => 'manual', 'created_by' => $request->user()->id]);

        return response()->json(['pickup' => $this->pickup($pickup)], 201);
    }

    /** Correct a registered visit to the PO box; only the fields sent change. */
    public function updatePickup(Request $request, MailboxPickup $pickup)
    {
        $data = $request->validate([
            'picked_up_at'         => 'sometimes|required|date|before_or_equal:+10 minutes',
            'charged_count'        => 'nullable|integer|min:0|max:5000',
            'charged_amount_cents' => 'nullable|integer|min:0|max:100000000',
            'note'                 => 'nullable|string|max:2000',
        ]);
        if (isset($data['picked_up_at'])) {
            $data['picked_up_at'] = Carbon::parse($data['picked_up_at'])->utc();
        }
        $pickup->update($data);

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
     * Read a WhatsApp "Export chat" .txt of the PO box's chat. Only the PO box's own messages count: the sender given, else the
     * one who wrote the most tracking numbers (`sender` and `senders` say who was taken). dry_run=1 saves nothing and adds sample
     * rows. tz: the phone's zone (default America/Los_Angeles).
     */
    public function import(Request $request)
    {
        $data = $request->validate([
            'file'    => 'required|file|max:20480',
            'tz'      => 'nullable|timezone',
            'sender'  => 'nullable|string|max:200',
            'dry_run' => 'nullable|boolean',
        ]);
        $txt = (string) file_get_contents($request->file('file')->getRealPath());
        abort_if(str_starts_with($txt, "PK\x03\x04"), 422, 'This is a .zip: open it and upload the .txt inside.');
        $messages = MailboxNoticeText::parseExport($txt, $data['tz'] ?? 'America/Los_Angeles');
        abort_if(! $messages, 422, 'No WhatsApp messages found in this file.');

        $senders = [];
        foreach ($messages as &$m) {
            $m['numbers'] = MailboxNoticeText::trackingNumbers((string) $m['text']);
            $senders[$m['sender']] ??= ['name' => (string) $m['sender'], 'messages' => 0, 'tracking_numbers' => 0];
            $senders[$m['sender']]['messages']++;
            $senders[$m['sender']]['tracking_numbers'] += count($m['numbers']);
        }
        unset($m);
        usort($senders, fn ($a, $b) => [$b['tracking_numbers'], $b['messages']] <=> [$a['tracking_numbers'], $a['messages']]);
        $sender = $data['sender'] ?? $senders[0]['name'];
        $theirs = array_values(array_filter($messages, fn ($m) => (string) $m['sender'] === $sender));
        abort_if(! $theirs, 422, 'Nobody with that name wrote in this chat.');

        $dryRun = $request->boolean('dry_run');
        $saved = (new MailboxNoticeStore())->save('import', array_map(fn ($m) => ['id' => $m['external_id'], 'at' => $m['received_at'],
            'text' => $m['text'], 'numbers' => $m['numbers']], $theirs), $dryRun);

        return response()->json([
            'messages'         => count($theirs),
            'created'          => $saved['created'],
            'updated'          => $saved['updated'],
            'without_tracking' => count(array_filter($theirs, fn ($m) => ! $m['numbers'])),
            'sender'           => $sender,
            'senders'          => $senders,
        ] + ($dryRun ? ['dry_run' => true, 'sample' => $saved['sample']] : []));
    }

    /**
     * Suite posts the PO box's WhatsApp messages here (a token with only the 'mailbox:ingest' ability, or an admin). Safe to
     * repeat: a message already here is only filled in where it was blank. created / updated count packages (rows).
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
            $given = array_filter(array_map(fn ($t) => strtoupper(trim($t)), $m['tracking_numbers'] ?? []), fn ($t) => MailboxNoticeText::key($t) !== '');

            return [
                'id' => $m['message_id'], 'at' => Carbon::parse($m['received_at'])->utc(), 'text' => $m['text'] ?? null,
                'media_url' => $m['media_url'] ?? null, 'raw_type' => $m['raw_type'] ?? null,
                'numbers' => [
                    ...array_map(fn ($t) => MailboxNoticeText::trackingNumbers($t)[0] ?? ['tracking' => $t, 'carrier' => null], array_values($given)),
                    ...MailboxNoticeText::trackingNumbers($m['text'] ?? ''),
                ],
            ];
        }, $data['messages']));

        return response()->json(['created' => $saved['created'], 'updated' => $saved['updated']]);
    }

    private function pickup(MailboxPickup $p): array
    {
        return ['id' => $p->id, 'picked_up_at' => $p->picked_up_at->toIso8601ZuluString(), 'charged_count' => $p->charged_count,
            'charged_amount_cents' => $p->charged_amount_cents, 'note' => $p->note, 'source' => $p->source];
    }
}
