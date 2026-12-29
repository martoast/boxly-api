<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * PO BOX CHECK ("Cuadre del buzón", Alex 2026-12-28): every package the PO box announced (WhatsApp) and charged (receipt) is
 * checked off against what San Diego scanned, one chapter per pickup.
 *
 * reconcile() is the whole rule set and touches no database: plain rows in, chapters with their rows out. The methods below it
 * load a bounded range (four queries, whatever its size) and cut out what a screen asks for. Times inside are UTC seconds.
 */
class MailboxReconciler
{
    const DAY = 86400;
    const SESSION_GAP = 3 * 3600;         // a longer pause between two scans starts another session
    const PICKUP_BEFORE = 3 * 3600;       // a session may start this long before its registered pickup…
    const PICKUP_AFTER = self::DAY;       // …or this long after it
    const MATCH_WINDOW = 45 * self::DAY;  // notice and scan, either way
    const PROBABLE_WINDOW = 14 * self::DAY;
    const MIN_KEY = 8;                    // two rows are never matched on fewer characters
    const RECENT = 3600;                  // announced this shortly before the cutoff: maybe in the next pickup
    const TO_SCAN = self::DAY;            // a pickup may wait this long to be scanned before it counts as a difference
    const FLAG_DAYS = 60;
    // A match reaches 45 days, and the row it competes with 45 more: that much is loaded around what is shown.
    const MARGIN = 2 * self::MATCH_WINDOW;
    const MAX_DAYS = 730;                 // one page of the history never looks further back than this

    /**
     * @param array $scans       [{id, at, tracking_number, other_tracking[], barcodes[], carrier, recipient_name, image_url, by}]
     * @param array $notices     [{id, at, tracking_number, carrier, text}]
     * @param array $pickups     [{id, at, charged_count, charged_amount_cents, note, source}]
     * @param array $resolutions [{id, notice_id, label_scan_id, reason, note, by, at}]
     * @param int|null $firstNotice when the first notice of all arrived (default: the first one given)
     * @return array{chapters: array, open: array} chapters oldest first; each is a Chapter of the API plus 'rows' and 'cutoff'
     */
    public static function reconcile(array $scans, array $notices, array $pickups, array $resolutions, int $now, ?int $firstNotice = null): array
    {
        $byTime = fn ($a, $b) => [$a['at'], $a['id']] <=> [$b['at'], $b['id']];
        usort($scans, $byTime);
        usort($notices, $byTime);
        usort($pickups, $byTime);
        $firstNotice ??= $notices[0]['at'] ?? null;

        [$pairs, $duplicates] = self::match($scans, $notices);
        $noticeOf = [];
        foreach ($pairs as $n => [$s, $status]) {
            $noticeOf[$s] = $n;
        }
        $resolved = ['n' => [], 'c' => []];
        foreach ($resolutions as $r) {
            $resolved[$r['notice_id'] ? 'n' : 'c'][$r['notice_id'] ?: $r['label_scan_id']] = $r;
        }

        [$chapters, $chapterOfScan] = self::chapters($scans, $pickups);
        $open = count($chapters); // the index of the open chapter: past the last cutoff
        $chapters[] = ['key' => 'open', 'cutoff' => null, 'scans' => [], 'pickups' => []];

        // each notice belongs to the first chapter that closed after it arrived
        $own = array_fill(0, $open + 1, []);
        for ($i = 0, $c = 0; $i < count($notices); $i++) {
            while ($c < $open && $chapters[$c]['cutoff'] < $notices[$i]['at']) $c++;
            $own[$c][] = $i;
        }

        $out = [];
        $laterPickupDone = false; // a later pickup was scanned, or had its day to be: "maybe in the next one" is over
        for ($c = $open; $c >= 0; $c--) {
            $ch = $chapters[$c];
            $isOpen = $c === $open;
            $toScan = ! $isOpen && ! $ch['scans'];
            $pending = $isOpen || ($toScan && $now - $ch['cutoff'] < self::TO_SCAN);
            $noData = ! $isOpen && ($firstNotice === null || $ch['cutoff'] < $firstNotice);

            // over half of its notices without a number: only totals can be compared, no single package is called missing
            $real = array_filter($own[$c], fn ($n) => ! isset($duplicates[$n]));
            $blank = count(array_filter($real, fn ($n) => ! $notices[$n]['key']));
            $totalsOnly = $noData || $blank * 2 > count($real);

            $rows = [];
            foreach ($own[$c] as $n) {
                if (isset($pairs[$n])) { // shown with its scan; the pickup it did not come in says so
                    [$s, $kind] = $pairs[$n];
                    if ($kind === 'matched' && $chapterOfScan[$s] > $c) {
                        $rows[] = self::row('late', $ch['key'], $notices[$n], $scans[$s], $resolved, $chapters[$chapterOfScan[$s]]['key']);
                    }
                    continue;
                }
                $status = match (true) {
                    isset($duplicates[$n]) => 'duplicate_notice',
                    $pending => 'waiting',
                    ! $notices[$n]['key'] => 'unreadable_notice',
                    $totalsOnly => 'waiting', // has a number, but its pickup is compared by totals only
                    ! $laterPickupDone && $ch['cutoff'] - $notices[$n]['at'] < self::RECENT => 'recent',
                    default => 'missing',
                };
                $rows[] = self::row($status, $ch['key'], $notices[$n], null, $resolved);
            }
            foreach ($ch['scans'] as $s) {
                $n = $noticeOf[$s] ?? null;
                $status = match (true) {
                    $n !== null => $pairs[$n][1],
                    ! $scans[$s]['readable'] => 'unreadable_scan',
                    $totalsOnly => 'waiting',
                    default => 'unannounced',
                };
                $rows[] = self::row($status, $ch['key'], $n === null ? null : $notices[$n], $scans[$s], $resolved);
            }

            $counts = self::counts($rows, $ch);
            $out[$c] = [
                'key'           => $ch['key'],
                'state'         => $isOpen ? 'open' : ($toScan ? 'to_scan' : 'closed'),
                'level'         => $pending ? 'pending' : self::level($counts, $rows, $noData, $totalsOnly, $toScan),
                'mode'          => $totalsOnly ? 'counts' : 'tracking',
                'from'          => $c > 0 ? self::iso($chapters[$c - 1]['cutoff']) : null,
                'to'            => self::iso($ch['cutoff']),
                'first_scan_at' => $ch['scans'] ? self::iso($scans[$ch['scans'][0]]['at']) : null,
                'last_scan_at'  => $ch['scans'] ? self::iso($scans[end($ch['scans'])]['at']) : null,
                'scanned_by'    => implode(', ', array_unique(array_filter(array_map(fn ($s) => $scans[$s]['by'] ?? null, $ch['scans'])))) ?: null,
                'pickups'       => array_map(fn ($p) => ['id' => $p['id'], 'picked_up_at' => self::iso($p['at']), 'charged_count' => $p['charged_count'],
                    'charged_amount_cents' => $p['charged_amount_cents'], 'note' => $p['note'], 'source' => $p['source']], $ch['pickups']),
                'counts'        => $counts,
                'rows'          => $rows,
                'cutoff'        => $ch['cutoff'],
            ];
            $laterPickupDone = $laterPickupDone || (! $isOpen && ! $pending);
        }
        ksort($out);

        return ['open' => array_pop($out), 'chapters' => $out];
    }

    /**
     * Pair notices with scans over the whole range. Adds each notice's 'key' and each scan's 'readable'.
     * @return array{0: array<int, array{0: int, 1: string}>, 1: array<int, int>} notice index => [scan index, matched|probable];
     *         repeated notice index => the first notice of that number
     */
    private static function match(array &$scans, array &$notices): array
    {
        $scansByKey = $scansByTail = [];
        foreach ($scans as $s => &$scan) {
            $text = fn ($v) => is_string($v) || is_int($v) ? MailboxNoticeText::key((string) $v) : '';
            $numbers = array_filter(array_map($text, [$scan['tracking_number'], ...array_values($scan['other_tracking'] ?? [])]));
            $scan['readable'] = (bool) $numbers;
            foreach (array_unique([...$numbers, ...array_map($text, array_values($scan['barcodes'] ?? []))]) as $key) {
                if (strlen($key) < self::MIN_KEY) continue;
                $scansByKey[$key][] = $s;
                $scansByTail[substr($key, -self::MIN_KEY)][$s] = $s;
            }
        }
        unset($scan);

        // THE SAME NUMBER ANNOUNCED AGAIN is one package: its first notice stands for it, and any of them may be the nearest
        $duplicates = $first = $times = $byTail = [];
        foreach ($notices as $n => &$notice) {
            $key = $notice['key'] = $notice['tracking_number'] ? MailboxNoticeText::key((string) $notice['tracking_number']) : '';
            if ($key === '') continue;
            if (isset($first[$key]) && $notice['at'] - $notices[$first[$key]]['at'] <= self::MATCH_WINDOW) {
                $duplicates[$n] = $first[$key];
                $times[$first[$key]][] = $notice['at'];
                continue;
            }
            $first[$key] = $n;
            $times[$n] = [$notice['at']];
            if (strlen($key) >= self::MIN_KEY) $byTail[substr($key, -self::MIN_KEY)][] = $n;
        }
        unset($notice);

        // exact: nearest in time first, each scan once
        $candidates = [];
        foreach ($times as $n => $ats) {
            foreach ($scansByKey[$notices[$n]['key']] ?? [] as $s) {
                $diff = min(array_map(fn ($at) => abs($at - $scans[$s]['at']), $ats));
                if ($diff <= self::MATCH_WINDOW) $candidates[] = [$diff, $n, $s];
            }
        }
        sort($candidates);
        $pairs = $taken = [];
        foreach ($candidates as [, $n, $s]) {
            if (isset($pairs[$n]) || isset($taken[$s])) continue;
            $pairs[$n] = [$s, 'matched'];
            $taken[$s] = true;
        }

        // probable: the same ending, and nobody else near in time has it on either side (already matched ones count as somebody)
        foreach ($byTail as $tail => $group) {
            foreach ($group as $n) {
                if (isset($pairs[$n])) continue;
                $near = array_values(array_filter($scansByTail[$tail] ?? [], fn ($s) => abs($scans[$s]['at'] - $notices[$n]['at']) <= self::PROBABLE_WINDOW));
                if (count($near) !== 1 || isset($taken[$near[0]])) continue;
                $rivals = array_filter($group, fn ($m) => abs($scans[$near[0]]['at'] - $notices[$m]['at']) <= self::PROBABLE_WINDOW);
                if (count($rivals) !== 1) continue;
                $pairs[$n] = [$near[0], 'probable'];
                $taken[$near[0]] = true;
            }
        }

        return [$pairs, $duplicates];
    }

    /** @return array{0: array, 1: array<int, int>} chapters by cutoff (scans as indexes), and each scan's chapter index */
    private static function chapters(array $scans, array $pickups): array
    {
        $sessions = [];
        foreach ($scans as $s => $scan) {
            if (! $s || $scan['at'] - $scans[$s - 1]['at'] > self::SESSION_GAP) {
                $sessions[] = ['key' => "s{$scan['id']}", 'cutoff' => $scan['at'], 'start' => $scan['at'], 'scans' => [], 'pickups' => []];
            }
            $sessions[count($sessions) - 1]['scans'][] = $s;
        }
        $chapters = $sessions;
        foreach ($pickups as $p) {
            foreach ($sessions as $i => $session) {
                if ($session['start'] >= $p['at'] - self::PICKUP_BEFORE && $session['start'] <= $p['at'] + self::PICKUP_AFTER) {
                    $chapters[$i]['pickups'][] = $p;
                    $chapters[$i]['cutoff'] = $p['at']; // pickups come in time order: the latest one stays
                    continue 2;
                }
            }
            $chapters[] = ['key' => "p{$p['id']}", 'cutoff' => $p['at'], 'scans' => [], 'pickups' => [$p]];
        }
        usort($chapters, fn ($a, $b) => $a['cutoff'] <=> $b['cutoff']);
        $of = [];
        foreach ($chapters as $c => $chapter) {
            foreach ($chapter['scans'] as $s) $of[$s] = $c;
        }

        return [$chapters, $of];
    }

    private static function row(string $status, string $chapter, ?array $notice, ?array $scan, array $resolved, ?string $lateChapter = null): array
    {
        $r = ($scan ? $resolved['c'][$scan['id']] ?? null : null) ?? ($notice ? $resolved['n'][$notice['id']] ?? null : null);
        if ($r && ! in_array($status, ['matched', 'late', 'duplicate_notice'], true)) {
            $status = 'resolved';
        }

        return [
            // the pickup a late package did NOT come in shows its notice: its scan is a row of another chapter
            'id'             => $scan && $status !== 'late' ? "c{$scan['id']}" : "n{$notice['id']}",
            'status'         => $status,
            'tracking'       => ($scan['tracking_number'] ?? null) ?: ($notice['tracking_number'] ?? null) ?: (array_values($scan['other_tracking'] ?? [])[0] ?? null),
            'carrier'        => $scan['carrier'] ?? $notice['carrier'] ?? null,
            'recipient_name' => $scan['recipient_name'] ?? null,
            'image_url'      => $scan['image_url'] ?? null,
            'notice'         => $notice ? ['id' => $notice['id'], 'received_at' => self::iso($notice['at']), 'text' => $notice['text']] : null,
            'scan'           => $scan ? ['id' => $scan['id'], 'created_at' => self::iso($scan['at'])] : null,
            'late_chapter'   => $lateChapter,
            'resolution'     => $r ? ['id' => $r['id'], 'reason' => $r['reason'], 'note' => $r['note'], 'by' => $r['by'], 'at' => self::iso($r['at'])] : null,
            'chapter_key'    => $chapter,
        ];
    }

    private static function counts(array $rows, array $chapter): array
    {
        $by = array_count_values(array_column($rows, 'status'));
        $charged = array_filter(array_column($chapter['pickups'], 'charged_count'), fn ($v) => $v !== null);

        return [
            // packages, not messages: a repeated notice is not one more. A late one counts where it was announced and where it came.
            'announced'   => count(array_filter($rows, fn ($r) => $r['notice'] && $r['status'] !== 'duplicate_notice')),
            // one receipt of two still missing: the total is not known yet, and a partial one would hide or invent a gap
            'charged'     => $charged && count($charged) === count($chapter['pickups']) ? array_sum($charged) : null,
            'scanned'     => count($chapter['scans']),
            'matched'     => $by['matched'] ?? 0,
            'missing'     => $by['missing'] ?? 0,
            'unannounced' => $by['unannounced'] ?? 0,
            'probable'    => $by['probable'] ?? 0,
            'late'        => $by['late'] ?? 0,
            'duplicate'   => $by['duplicate_notice'] ?? 0,
            'unreadable'  => ($by['unreadable_notice'] ?? 0) + ($by['unreadable_scan'] ?? 0),
            'resolved'    => $by['resolved'] ?? 0,
        ];
    }

    private static function level(array $n, array $rows, bool $noData, bool $totalsOnly, bool $toScan): string
    {
        $gap = $n['charged'] === null ? 0 : $n['charged'] - $n['scanned'];
        if ($n['missing'] > 0 || $gap > 0) return 'red';
        if ($noData) return 'no_data';
        if ($gap < 0 || $toScan) return 'amber';
        if (! $totalsOnly) {
            // announced and scanned can only differ here by rows that already say why (late, recent, repeated, settled)
            return $n['unannounced'] || $n['probable'] || $n['unreadable'] ? 'amber' : 'ok';
        }
        // totals: packages that came in another pickup are explained, and so is each row a person settled
        $diff = $n['announced'] - $n['late'] - $n['scanned'];
        $settled = array_filter($rows, fn ($r) => $r['status'] === 'resolved');
        $notices = count(array_filter($settled, fn ($r) => ! $r['scan']));
        $scans = count(array_filter($settled, fn ($r) => ! $r['notice']));

        return $diff > $notices || $diff < -$scans ? 'amber' : 'ok';
    }

    private static function iso(?int $at): ?string
    {
        return $at === null ? null : gmdate('Y-m-d\TH:i:s\Z', $at);
    }

    // ---- what the screens ask for -----------------------------------------------------------------

    /** The history page: the open chapter, `limit` chapters whose cutoff is before `before`, and what is still unresolved. */
    public function index(int $limit, ?int $before = null): array
    {
        $now = now()->getTimestamp();
        $recent = $this->between($now - self::FLAG_DAYS * self::DAY, $now);
        $end = $before ?? PHP_INT_MAX;
        $base = min($end, $now);
        $oldest = $this->oldest();
        for ($days = self::FLAG_DAYS; ; $days = min($days * 3, self::MAX_DAYS)) {
            $start = $base - $days * self::DAY;
            $view = $before === null && $days === self::FLAG_DAYS ? $recent : $this->between($start, $base);
            $found = array_values(array_filter(array_reverse($view['chapters']), fn ($c) => $c['cutoff'] < $end));
            $all = $oldest === null || $start <= $oldest;
            if (count($found) > $limit || $all || $days >= self::MAX_DAYS) break;
        }
        $page = array_slice($found, 0, $limit);
        // two chapters of the same second are never split between two pages (the next page starts BEFORE the last one)
        while ($page && isset($found[count($page)]) && $found[count($page)]['cutoff'] === end($page)['cutoff']) $page[] = $found[count($page)];
        $more = count($found) > count($page);
        $flags = $this->flagged($recent);

        return [
            'open'           => self::chapter($recent['open']),
            'chapters'       => array_map(self::chapter(...), $page),
            'last_notice_at' => self::iso(self::ts(DB::table('mailbox_notices')->max('received_at'))),
            'unresolved'     => [
                'missing'     => count(array_filter($flags, fn ($r) => $r['status'] === 'missing')),
                'unannounced' => count(array_filter($flags, fn ($r) => $r['status'] === 'unannounced')),
                'charged_gap' => array_sum(array_map(fn ($c) => $c['level'] === 'pending' || $c['counts']['charged'] === null ? 0
                    : max(0, $c['counts']['charged'] - $c['counts']['scanned']), $recent['chapters'])),
            ],
            'next_before'    => $more ? self::iso(end($page)['cutoff']) : ($all ? null : self::iso($start)),
        ];
    }

    /** One chapter with its rows, or null. A key that has since changed (a pickup that got its scans) finds its chapter. */
    public function show(string $key): ?array
    {
        $now = now()->getTimestamp();
        if ($key === 'open') {
            $found = $this->between($now, $now)['open'];
        } else {
            $id = (int) substr($key, 1);
            $isScan = $key[0] === 's';
            $at = self::ts($isScan
                ? DB::table('label_scans')->where('location', 'san_diego')->where('id', $id)->value('created_at')
                : DB::table('mailbox_pickups')->where('id', $id)->value('picked_up_at'));
            if ($at === null) return null;
            foreach ($this->between($at - 2 * self::DAY, $at + 2 * self::DAY, false)['chapters'] as $c) {
                $ids = $isScan ? array_map(fn ($r) => $r['status'] === 'late' ? null : $r['scan']['id'] ?? null, $c['rows']) : array_column($c['pickups'], 'id');
                if (in_array($id, $ids, true)) $found = $c;
            }
        }

        return isset($found) ? ['chapter' => self::chapter($found), 'rows' => $found['rows']] : null;
    }

    /** Every unresolved missing, probable or unannounced row of the last 60 days, newest pickup first. */
    public function flags(): array
    {
        $now = now()->getTimestamp();

        return $this->flagged($this->between($now - self::FLAG_DAYS * self::DAY, $now));
    }

    private function flagged(array $view): array
    {
        $rows = array_merge([], ...array_map(fn ($c) => $c['rows'], array_reverse($view['chapters'])));

        return array_values(array_filter($rows, fn ($r) => in_array($r['status'], ['missing', 'probable', 'unannounced'], true)));
    }

    private static function chapter(array $c): array
    {
        unset($c['rows'], $c['cutoff']);

        return $c;
    }

    /** The chapters whose cutoff is in [from, to] (all loaded ones when $cut is false), matched against everything near them. */
    private function between(int $from, int $to, bool $cut = true): array
    {
        [$lo, $hi] = [gmdate('Y-m-d H:i:s', $from - self::MARGIN), gmdate('Y-m-d H:i:s', $to + self::MARGIN)];
        $list = fn ($json) => is_array($v = json_decode((string) $json, true)) ? $v : [];

        $scans = DB::table('label_scans as s')->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.location', 'san_diego')->whereBetween('s.created_at', [$lo, $hi])
            ->get(['s.id', 's.created_at', 's.tracking_number', 's.other_tracking', 's.barcodes', 's.carrier', 's.recipient_name', 's.image_url', 'u.name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'at' => self::ts($s->created_at), 'tracking_number' => $s->tracking_number,
                'other_tracking' => $list($s->other_tracking), 'barcodes' => $list($s->barcodes), 'carrier' => $s->carrier,
                'recipient_name' => $s->recipient_name, 'image_url' => $s->image_url, 'by' => $s->name])->all();
        $notices = DB::table('mailbox_notices')->whereBetween('received_at', [$lo, $hi])
            ->get(['id', 'received_at', 'tracking_number', 'carrier', 'text'])
            ->map(fn ($n) => ['id' => (int) $n->id, 'at' => self::ts($n->received_at), 'tracking_number' => $n->tracking_number,
                'carrier' => $n->carrier, 'text' => $n->text])->all();
        $pickups = DB::table('mailbox_pickups')->whereBetween('picked_up_at', [$lo, $hi])
            ->get(['id', 'picked_up_at', 'charged_count', 'charged_amount_cents', 'note', 'source'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'at' => self::ts($p->picked_up_at), 'note' => $p->note, 'source' => $p->source,
                'charged_count' => $p->charged_count === null ? null : (int) $p->charged_count,
                'charged_amount_cents' => $p->charged_amount_cents === null ? null : (int) $p->charged_amount_cents])->all();
        $resolutions = DB::table('mailbox_resolutions as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->leftJoin('mailbox_notices as n', 'n.id', '=', 'r.notice_id')->leftJoin('label_scans as s', 's.id', '=', 'r.label_scan_id')
            ->where(fn ($q) => $q->whereBetween('n.received_at', [$lo, $hi])->orWhereBetween('s.created_at', [$lo, $hi]))
            ->get(['r.id', 'r.notice_id', 'r.label_scan_id', 'r.reason', 'r.note', 'r.updated_at', 'u.name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'notice_id' => (int) $r->notice_id ?: null, 'label_scan_id' => (int) $r->label_scan_id ?: null,
                'reason' => $r->reason, 'note' => $r->note, 'by' => $r->name, 'at' => self::ts($r->updated_at)])->all();

        $view = self::reconcile($scans, $notices, $pickups, $resolutions, now()->getTimestamp(), self::ts(DB::table('mailbox_notices')->min('received_at')));
        if ($cut) {
            $view['chapters'] = array_values(array_filter($view['chapters'], fn ($c) => $c['cutoff'] >= $from && $c['cutoff'] <= $to + self::PICKUP_BEFORE));
        }

        return $view;
    }

    private function oldest(): ?int
    {
        $all = array_filter([self::ts(DB::table('label_scans')->where('location', 'san_diego')->min('created_at')), self::ts(DB::table('mailbox_pickups')->min('picked_up_at'))]);

        return $all ? min($all) : null;
    }

    /** A stored date-time (UTC, no zone) as seconds. */
    private static function ts(?string $stored): ?int
    {
        return $stored === null ? null : (new \DateTimeImmutable($stored, new \DateTimeZone('UTC')))->getTimestamp();
    }
}
