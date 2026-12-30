<?php

namespace App\Services;

use App\Mail\MailboxAlertMail;
use App\Models\MailboxAlert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * WHO IS TOLD WHEN THE PO BOX DOES NOT ADD UP (Alex, 2026-12-28): an email per pickup that is red or never got its receipt, and one when the
 * notices or the receipts stop arriving. What is wrong is decided by MailboxReconciler (level, reasons); this only decides when to say it, once.
 */
class MailboxAlerts
{
    const TZ = 'America/Los_Angeles';
    const MAX_AGE = 3 * 86400;       // a pickup finished longer ago is not news
    const NOTICE_DAYS = 3;           // PO box working days (Monday to Saturday) without a notice
    const RECEIPT_DAYS = 7;          // …and how long something may wait for a receipt
    const STUCK = 3600;              // a claim this old was cut off in the middle (a deploy): try again
    const FIRST_RUN = 'first_run';
    const READER = 'reader_started'; // the first notice the reader on WhatsApp Web sent
    const READER_WAIT = 1800;        // Suite's blank notice waits this long for its words

    public function __construct(private MailboxReconciler $check) {}

    /**
     * @param bool $dryRun stores and sends nothing
     * @return array{first_run: bool, alerts: array<int, array{key: string, subject: string, status: string, alert: array}>}
     *         status: sent | failed | taken (another run has it) | seen (first run) | dry
     */
    public function run(bool $dryRun = false): array
    {
        $now = now()->getTimestamp();
        $began = MailboxAlert::where('event_key', self::FIRST_RUN)->first()?->claimed_at->getTimestamp();
        $first = $began === null;
        // what was over before the alerts began is known already. Receipts of those days may still come in: it is about when things happened
        $events = [...$this->pickups($now, $began ?? 0), ...$this->silences($now, $began ?? 0), ...$this->reader($now)];
        $out = [];
        if ($first && ! $dryRun) {
            DB::transaction(function () use ($events) {
                MailboxAlert::insertOrIgnore($this->values(self::FIRST_RUN, self::FIRST_RUN, 'seen'));
                foreach ($events as $e) MailboxAlert::insertOrIgnore($this->values($e['key'], $e['kind'], 'seen', $e));
            });
        }
        foreach ($events as $e) {
            $status = $first ? 'seen' : ($dryRun ? 'dry' : $this->tell($e));
            $out[] = ['key' => $e['key'], 'subject' => $e['alert']['subject'], 'status' => $status, 'alert' => $e['alert']];
        }

        return ['first_run' => $first, 'alerts' => $out];
    }

    // ---- sending, once ----------------------------------------------------------------------------

    /** @param array $e {key, kind, refs, alert}. $to: another address (the box photos' alarm sends the same way) */
    public function tell(array $e, ?string $to = null): string
    {
        if (! $this->claim($e)) return 'taken';
        try {
            Mail::to($to ?? config('mailbox.alert_email'))->send(new MailboxAlertMail($e['alert']));
        } catch (\Throwable $error) {
            Log::error('mailbox-alerts: the alert email could not be sent', ['event' => $e['key'], 'error' => $error->getMessage()]);
            MailboxAlert::where('event_key', $e['key'])->update(['status' => 'failed']);

            return 'failed';
        }
        MailboxAlert::where('event_key', $e['key'])->update(['status' => 'sent', 'sent_at' => now()]);

        return 'sent';
    }

    /** One run gets it: the unique key decides between two, and a failed or cut-off one is taken over by one of them. */
    private function claim(array $e): bool
    {
        if (MailboxAlert::insertOrIgnore($this->values($e['key'], $e['kind'], 'sending', $e))) return true;

        return (bool) MailboxAlert::where('event_key', $e['key'])
            ->where(fn ($q) => $q->where('status', 'failed')->orWhere(fn ($q) => $q->where('status', 'sending')->where('claimed_at', '<', now()->subSeconds(self::STUCK))))
            ->update(['status' => 'sending', 'claimed_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'subject' => $e['alert']['subject'], 'refs' => json_encode($e['refs'])]);
    }

    private function values(string $key, string $kind, string $status, array $e = []): array
    {
        return ['event_key' => $key, 'kind' => $kind, 'status' => $status, 'subject' => $e['alert']['subject'] ?? null, 'refs' => json_encode($e['refs'] ?? null),
            'attempts' => $status === 'sending' ? 1 : 0, 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    }

    // ---- a pickup that does not add up ------------------------------------------------------------

    private function pickups(int $now, int $began): array
    {
        $told = MailboxAlert::where('kind', 'pickup')->whereIn('status', ['sent', 'seen'])->orderBy('id')->get();

        $events = [];
        foreach ($this->check->recent(10) as $c) {
            $finished = max($this->ts($c['last_scan_at']) ?? 0, $c['cutoff']);
            if ($finished <= $began || $finished < $now - self::MAX_AGE || $c['level'] === 'pending') continue;
            // red before its receipt came: with it the mail says the whole story
            if ($c['counts']['charged'] === null && $now - $finished < MailboxReconciler::RECEIPT_WAIT) continue;
            if ($c['level'] !== 'red' && ! in_array('no_receipt', $c['reasons'], true)) continue;

            // ONE MAIL PER PICKUP, by what it is made of: its key changes with its first scan and its receipt. A pickup is told by its own id;
            // one without any (told as "no receipt") by its scans, and the receipt that comes later is of the same one
            $ids = array_column($c['pickups'], 'id');
            $byScans = $told->filter(fn ($a) => array_intersect($c['scan_ids'], $a->refs['scans'] ?? []));
            $before = $told->filter(fn ($a) => array_intersect($ids, $a->refs['pickups'] ?? []))->merge($byScans)->sortBy('id');
            $new = array_values(array_diff($ids, ...$told->map(fn ($a) => $a->refs['pickups'] ?? [])->all()));
            $key = 'pickup:' . ($new ? 'p' . min($new) : 's' . ($c['scan_ids'][0] ?? ''));
            $late = false;
            if ($before->isNotEmpty() && $before->every(fn ($a) => $a->status === 'sent' && ! empty($a->refs['no_receipt']))) {
                // THE ONE SECOND MAIL: "no receipt" was told, it came after all, and packages are missing
                if ($c['level'] !== 'red' || $c['counts']['charged'] === null) continue;
                $key = 'late_receipt:' . $before->first()->event_key;
                $late = true;
            } elseif (($ids && ! $new) || $byScans->isNotEmpty()) {
                continue;
            }
            $events[] = ['key' => $key, 'kind' => 'pickup', 'refs' => ['pickups' => $ids, 'scans' => $ids ? [] : $c['scan_ids'], 'no_receipt' => $c['level'] !== 'red'],
                'alert' => $this->pickupAlert($c, $late)];
        }

        return $events;
    }

    private function pickupAlert(array $c, bool $late): array
    {
        $n = $c['counts'];
        $last = end($c['pickups']) ?: null;
        $day = $this->day($last['picked_up_at'] ?? $c['first_scan_at']);
        $gone = max($n['missing'], $n['charged_gap']);
        $numbers = fn (string $status) => array_values(array_filter(array_map(fn ($r) => $r['status'] === $status ? $r['tracking'] : null, $c['rows'])));
        $missing = $numbers('missing');
        // charged, and announced just before paying ("maybe in the next one" on the screen): the likeliest ones
        if (count($missing) < $gone) $missing = [...$missing, ...$numbers('recent')];
        $lines = $late ? ['Ya llegó el recibo que faltaba.'] : [];
        $untouched = $c['state'] === 'to_scan' && ! $n['in_tijuana'];
        if ($untouched) {
            $subject = "No se ha escaneado la recolección del {$day}" . ($n['charged'] ? ' (' . $this->packages($n['charged']) . ')' : '');
            $lines[] = 'Se recogió y pasó más de un día sin que se escaneara ningún paquete en San Diego.';
        } elseif ($c['level'] === 'red') {
            $subject = ($gone === 1 ? 'Falta ' : 'Faltan ') . $this->packages($gone) . " de la recolección del {$day}";
            if ($n['charged_gap'] > 0) $lines[] = "El buzón cobró {$this->packages($n['charged'])} y escaneamos {$n['scanned']}.";
        } else {
            $subject = "No llegó el recibo de la recolección del {$day}";
            $lines[] = 'Pasó más de un día y no sabemos cuántos paquetes cobró el buzón. Sin ese número no podemos asegurar que estén todos.';
        }
        if (count($missing) < $gone && ! $untouched) {
            $lines[] = $c['mode'] === 'counts' ? 'Los avisos no traen número de rastreo: solo podemos comparar los totales, no decir cuáles faltan. Pueden ser sobres o cajas que no se escanearon.'
                : 'No todos los que faltan tienen número. Pueden ser sobres o cajas que no se escanearon.';
        }
        if ($n['in_tijuana']) $lines[] = $n['in_tijuana'] === 1 ? '1 paquete no se escaneó en San Diego, pero llegó a Tijuana.' : "{$n['in_tijuana']} paquetes no se escanearon en San Diego, pero llegaron a Tijuana.";
        if ($c['level'] === 'red' && $n['charged'] === null) $lines[] = 'Tampoco ha llegado el recibo.';

        $more = count($missing) - 40;

        return [
            'subject'  => $subject,
            'counts'   => ['Avisados' => $n['announced'], 'Cobrados' => $n['charged'] ?? '—', 'Escaneados' => $n['scanned']],
            'lines'    => $lines,
            'receipts' => count($c['pickups']) < 2 ? [] : array_map(fn ($p) => $this->when($p['picked_up_at']) . ': cobrados ' . ($p['charged_count'] ?? $p['charged_derived'] ?? '—') . ", avisados {$p['announced']}", $c['pickups']),
            'missing'  => $more > 0 ? [...array_slice($missing, 0, 40), "y {$more} más"] : $missing,
            'url'      => $this->url('?c=' . ($last ? "p{$last['id']}" : $c['key'])), // a pickup's own id keeps opening it when the key changes
            'button'   => 'Ver la recolección',
        ];
    }

    // ---- the PO box gone quiet --------------------------------------------------------------------

    /** One event per silence: its key is the last thing that did arrive. */
    private function silences(int $now, int $began): array
    {
        $events = [];
        $add = function (string $kind, int $since, string $subject, array $lines) use (&$events) {
            $events["{$kind}:{$since}"] ??= ['key' => "{$kind}:{$since}", 'kind' => $kind, 'refs' => null, 'alert' => ['subject' => $subject, 'counts' => null, 'lines' => $lines,
                'receipts' => [], 'missing' => [], 'url' => $this->url(), 'button' => 'Abrir el cuadre del buzón']];
        };
        $why = 'Puede ser que WhatsApp se desconectó en Suite, o que el buzón cambió de número.';
        $lastNotice = $this->ts(DB::table('mailbox_notices')->max('received_at'));
        if ($lastNotice !== null && $now >= $this->workingDaysAfter($lastNotice, self::NOTICE_DAYS)) {
            $add('notices_silent', $lastNotice, 'Dejaron de llegar los avisos del buzón', ["El último aviso llegó el {$this->when($lastNotice)} Van " . self::NOTICE_DAYS . ' días de trabajo del buzón sin ninguno.', $why]);
        }

        $recent = $this->check->recent(30);
        foreach ($recent as $c) { // a whole pickup, not a receipt: two are paid minutes apart, and one package more or less is normal
            if ($c['level'] === 'pending' || $c['level'] === 'no_data' || $c['counts']['announced'] > 0 || $c['counts']['charged'] < 2) continue;
            if ($c['cutoff'] <= $began || $c['cutoff'] < $now - self::MAX_AGE) continue;
            $since = $this->ts(DB::table('mailbox_notices')->where('received_at', '<=', gmdate('Y-m-d H:i:s', $c['cutoff']))->max('received_at'));
            if ($since === null) continue;
            $add('notices_silent', $since, 'Dejaron de llegar los avisos del buzón', ["El buzón cobró {$this->packages($c['counts']['charged'])} el {$this->day($c['cutoff'])} y no llegó ningún aviso de ellos. El último fue el {$this->when($since)}", $why]);
        }

        // never on days alone (a holiday week has no receipts): something announced or scanned has to be waiting for one
        // (a count typed by hand is as good as its receipt)
        $lastReceipt = $this->ts(DB::table('mailbox_pickups')->where(fn ($q) => $q->where('source', 'receipt')->orWhereNotNull('charged_count'))->max('picked_up_at'));
        if ($lastReceipt !== null && DB::table('mailbox_pickups')->where('source', 'receipt')->exists()) {
            $waiting = array_filter([$this->ts(DB::table('mailbox_notices')->where('received_at', '>', gmdate('Y-m-d H:i:s', $lastReceipt))->min('received_at')),
                ...array_map(fn ($c) => $c['cutoff'] > $lastReceipt && $c['counts']['charged'] === null ? $this->ts($c['first_scan_at']) : null, $recent)]);
            if ($waiting && $now > Carbon::createFromTimestamp(min($waiting), self::TZ)->addDays(self::RECEIPT_DAYS)->getTimestamp()) {
                $add('receipts_silent', $lastReceipt, 'Dejaron de llegar los recibos del buzón', ["El último cobro que tenemos es del {$this->when($lastReceipt)}, y desde el {$this->day(min($waiting))} hay paquetes esperando uno.",
                    'Puede ser que el correo de los recibos se desconectó en Suite, o que el recibo cambió de formato.']);
            }
        }

        return array_values($events);
    }

    /** The reader works from now on: its silence is worth a mail. Called with every batch, kept once. */
    public static function readerStarted(): void
    {
        MailboxAlert::insertOrIgnore(['event_key' => self::READER, 'kind' => self::READER, 'status' => 'seen', 'attempts' => 0, 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * THE WHATSAPP WINDOW ON OMARCHY STOPPED READING: Suite's notice arrived without words and half an hour later nothing filled it in, nor
     * any after the last one that was read. Told once per stop, and once more when it reads again.
     */
    private function reader(int $now): array
    {
        $started = MailboxAlert::where('event_key', self::READER)->first()?->claimed_at->getTimestamp();
        if ($started === null) return [];
        $since = max($started, $this->ts(DB::table('mailbox_notices')->whereNotNull('text')->max('received_at')) ?? 0);
        $event = fn (string $key, string $subject, array $lines) => ['key' => $key, 'kind' => 'reader', 'refs' => ['since' => $since], 'alert' => ['subject' => $subject, 'counts' => null,
            'lines' => $lines, 'receipts' => [], 'missing' => [], 'url' => $this->url(), 'button' => 'Abrir el cuadre del buzón']];

        $waiting = DB::table('mailbox_notices')->whereNull('text')->where('received_at', '>', gmdate('Y-m-d H:i:s', $since + 60))->where('received_at', '<=', gmdate('Y-m-d H:i:s', $now - self::READER_WAIT));
        if ($n = $waiting->count()) {
            return [$event("reader_silent:{$since}", 'La computadora dejó de leer los avisos del buzón', [
                ($n === 1 ? 'Llegó 1 aviso' : "Llegaron {$n} avisos") . " sin número de rastreo. El último que se leyó completo es del {$this->when($since)}",
                'Revisa que la computadora omarchy esté prendida y con internet, y que su ventana de WhatsApp siga vinculada. Mientras tanto solo se comparan los totales.'])];
        }
        $last = MailboxAlert::where('kind', 'reader')->where('event_key', 'like', 'reader_silent:%')->orderByDesc('id')->first();
        if ($last?->status === 'sent' && $since > (int) ($last->refs['since'] ?? 0)) {
            return [$event("reader_back:{$last->refs['since']}", 'La computadora ya volvió a leer los avisos del buzón', ['Los avisos llegan otra vez con su número de rastreo. No hay que hacer nada.'])];
        }

        return [];
    }

    /** The same hour, that many days of Monday to Saturday later, by San Diego's clock. A Sunday counts from its end. */
    private function workingDaysAfter(int $at, int $days): int
    {
        $t = Carbon::createFromTimestamp($at, self::TZ);
        if ($t->isSunday()) $t->endOfDay();
        while ($days > 0) {
            if (! $t->addDay()->isSunday()) $days--;
        }

        return $t->getTimestamp();
    }

    // ---- words ------------------------------------------------------------------------------------

    private function packages(int $n): string
    {
        return $n . ($n === 1 ? ' paquete' : ' paquetes');
    }

    private function day(int|string $at): string
    {
        $t = Carbon::createFromTimestamp($this->ts($at), self::TZ);

        return $t->day . ' ' . ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][$t->month - 1];
    }

    /** Ends in "a.m." or "p.m.": no other full stop after it. */
    private function when(int|string $at): string
    {
        $t = Carbon::createFromTimestamp($this->ts($at), self::TZ);

        return $this->day($at) . ', ' . $t->format('g:i') . ($t->hour < 12 ? ' a.m.' : ' p.m.');
    }

    private function url(string $query = ''): string
    {
        return rtrim(config('app.frontend_url'), '/') . '/app/admin/mailbox-check' . $query;
    }

    private function ts(int|string|null $at): ?int
    {
        return is_string($at) ? Carbon::parse($at, 'UTC')->getTimestamp() : $at;
    }
}
