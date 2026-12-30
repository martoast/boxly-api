<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PO BOX CHECK ("Cuadre del buzón", Alex 2026-12-28): every package the PO box announced (WhatsApp) and charged (receipt) is
 * checked off against what San Diego scanned, one chapter per pickup.
 *
 * reconcile() is the whole rule set and touches no database: plain rows in, chapters with their rows out. The methods below it
 * load a bounded range (a fixed number of queries, whatever its size) and cut out what a screen asks for. Times inside are UTC seconds.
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
    const LONG_KEY = 12;                  // …and a repeated photo or a misread digit needs a whole number
    // where a settled package is: it explains a charge. "duplicate" and "other" do not say it.
    const EXPLAINS_CHARGE = ['found', 'not_ours', 'returned', 'with_po_box', 'lost'];
    const RECENT = 3600;                  // announced this shortly before the cutoff: maybe in the next pickup
    const RECENT_UNREGISTERED = self::PICKUP_BEFORE; // no pickup registered: the visit was some time before the first scan
    const SCANNING = 1800;                // the last scan is this recent: San Diego is still at it, nothing is missing yet
    const TO_SCAN = self::DAY;            // a pickup may wait this long to be scanned before it counts as a difference
    const LATE_SCAN = 3 * self::DAY;      // nobody scanned what a receipt charged: scans up to this long after it, without a pickup of their own, are its
    const RECEIPT_WAIT = self::DAY;       // the receipt is emailed: it may take this long after the last scan before it counts as lost
    const RED = ['missing', 'charged_gap'];
    const FLAG_DAYS = 60;
    // A match reaches 45 days, and the row it competes with 45 more: that much is loaded around what is shown.
    const MARGIN = 2 * self::MATCH_WINDOW;
    const MAX_DAYS = 730;                 // one page of the history never looks further back than this

    /**
     * @param array $scans       [{id, at, tracking_number, other_tracking[], barcodes[], carrier, recipient_name, image_url, by}]
     * @param array $notices     [{id, at, tracking_number, carrier, text, saved_at?}] saved_at: when we last wrote it
     * @param array $pickups     [{id, at, charged_count, charged_amount_cents, note, source, currency?, gap_settled?, gap_note?}]
     * @param array $resolutions [{id, notice_id, label_scan_id, reason, note, by, at}]
     * @param int|null $firstNotice when the first notice of all arrived (default: the first one given)
     * @param array $tijuana     [{id, at, tracking_number, other_tracking[], barcodes[], image_url}] what Tijuana scanned: only to know that a missing one arrived
     * @param int|null $firstReceipt the first emailed receipt (default: the first one given): from there on a pickup without one is not right
     * @param array $visits      [{id, at, finished, counted, left_count, pickup_id, ...}] guided pickups (App\Services\MailboxVisits); a scan's visit_id says its own.
     *        Without any, nothing changes
     * @param bool $nearMisses also offer pairs that differ in exactly one character (config mailbox.near_matches)
     * @return array{chapters: array, open: array} chapters oldest first; each is a Chapter of the API plus 'rows', 'cutoff' and 'scan_ids'
     */
    public static function reconcile(array $scans, array $notices, array $pickups, array $resolutions, int $now, ?int $firstNotice = null, bool $nearMisses = false, ?int $firstReceipt = null, array $tijuana = [], array $visits = []): array
    {
        $byTime = fn ($a, $b) => [$a['at'], $a['id']] <=> [$b['at'], $b['id']];
        usort($scans, $byTime);
        usort($notices, $byTime);
        usort($pickups, $byTime);
        $firstNotice ??= $notices[0]['at'] ?? null;
        $firstReceipt ??= array_values(array_filter($pickups, fn ($p) => $p['source'] === 'receipt'))[0]['at'] ?? null;

        $resolved = ['n' => [], 'c' => []];
        foreach ($resolutions as $r) {
            $resolved[$r['notice_id'] ? 'n' : 'c'][$r['notice_id'] ?: $r['label_scan_id']] = $r;
        }
        foreach ($pickups as &$p) {
            // a receipt saved with its amount only: 1 USD per package
            $cents = $p['charged_amount_cents'];
            $p['charged_derived'] = $p['charged_count'] === null && $cents > 0 && $cents % 100 === 0 && ($p['currency'] ?? 'USD') === 'USD' ? intdiv($cents, 100) : null;
        }
        unset($p);

        self::readKeys($scans);
        [$chapters, $chapterOfScan] = self::chapters($scans, $pickups, $visits);
        $copies = self::copies($scans, $chapters, $resolved);
        $visitsOf = self::visitsOf($visits, $scans, $copies, $chapters, $chapterOfScan, $now);
        [$pairs, $duplicates] = self::match($scans, $notices, $copies, $resolved, $nearMisses);
        $crossed = self::inTijuana($tijuana, $notices, $pairs, $duplicates);
        $noticeOf = [];
        foreach ($pairs as $n => [$s]) {
            $noticeOf[$s] = $n;
        }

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
            // a guided pickup says when it is over: until then it is not, and after it there is no half hour to wait
            $going = (bool) array_filter($visitsOf[$c] ?? [], fn ($v) => ! $v['over']);
            $last = $toScan || $isOpen ? null : $scans[end($ch['scans'])];
            $ended = $last && in_array($last['visit_id'] ?? 0, array_column($visitsOf[$c] ?? [], 'id'), true) && ! $going;
            $scanning = $last && ($going || ($now - $last['at'] < self::SCANNING && ! $ended));
            $pending = $isOpen || $scanning || ($toScan && $now - $ch['cutoff'] < self::TO_SCAN);
            // its notices were not (all) captured: they began after it closed, or in the middle of its days
            $noData = ! $isOpen && ($firstNotice === null || $ch['cutoff'] < $firstNotice || ($c > 0 && $chapters[$c - 1]['cutoff'] < $firstNotice));
            $recent = $ch['pickups'] ? self::RECENT : self::RECENT_UNREGISTERED;

            // over half of its notices without a number: only totals can be compared, no single package is called missing
            $real = array_filter($own[$c], fn ($n) => ! isset($duplicates[$n]));
            $blank = count(array_filter($real, fn ($n) => ! $notices[$n]['key']));
            $totalsOnly = $blank * 2 > count($real);

            $rows = [];
            foreach ($own[$c] as $n) {
                if (isset($pairs[$n])) { // shown with its scan; the pickup it did not come in says so
                    [$s, $kind, $number] = $pairs[$n];
                    if ($chapterOfScan[$s] > $c) {
                        $sure = $kind === 'matched' || self::confirmed($notices[$n], $scans[$s], $resolved);
                        $rows[] = self::row($sure ? 'late' : 'probable', $ch['key'], $notices[$n], $scans[$s], $resolved, $chapters[$chapterOfScan[$s]]['key'], $number);
                    }
                    continue;
                }
                $status = match (true) {
                    isset($duplicates[$n]) => 'duplicate_notice',
                    $pending => 'waiting',
                    ! $notices[$n]['key'] => 'unreadable_notice',
                    $totalsOnly => 'waiting', // has a number, but its pickup is compared by totals only
                    isset($crossed[$n]) => 'in_tijuana',
                    ! $laterPickupDone && $ch['cutoff'] - $notices[$n]['at'] < $recent => 'recent',
                    default => 'missing',
                };
                $rows[] = self::row($status, $ch['key'], $notices[$n], null, $resolved, tijuana: $status === 'in_tijuana' ? $crossed[$n] : null);
            }
            foreach ($ch['scans'] as $s) {
                $n = $noticeOf[$s] ?? null;
                $status = match (true) {
                    isset($copies[$s]) => 'duplicate_scan',
                    $n !== null => $pairs[$n][1],
                    ! $scans[$s]['readable'] => 'unreadable_scan',
                    $totalsOnly || $noData => 'waiting',
                    default => 'unannounced',
                };
                $rows[] = self::row($status, $ch['key'], $n === null ? null : $notices[$n], $scans[$s], $resolved, null, $pairs[$n][2] ?? null);
            }

            $counts = self::counts($rows, $ch, $resolved);
            // one notice more than was charged, and all that was charged is here: announced while paying. It comes in the next one, or is missing then
            $arrived = $counts['scanned'] + $counts['in_tijuana'];
            if ($counts['missing'] === 1 && ! $laterPickupDone && $counts['charged'] === $arrived && $counts['announced'] - $arrived === 1) {
                foreach ($rows as &$row) {
                    if ($row['status'] === 'missing') $row['status'] = 'recent';
                }
                unset($row);
                $counts = self::counts($rows, $ch, $resolved);
            }
            $lastScan = $ch['scans'] ? $scans[end($ch['scans'])]['at'] : null;
            $wantsReceipt = $counts['charged'] === null && $firstReceipt !== null && $ch['cutoff'] >= $firstReceipt;
            $receipt = ! $wantsReceipt ? null : ($now - ($lastScan ?? $ch['cutoff']) < self::RECEIPT_WAIT ? 'awaiting_receipt' : 'no_receipt');
            $reasons = $pending ? [] : self::reasons($counts, $rows, $totalsOnly, $toScan, $receipt);
            if ($noData) $reasons = array_values(array_intersect($reasons, self::RED));
            $out[$c] = [
                'key'           => $ch['key'],
                'state'         => $isOpen ? 'open' : ($toScan || $scanning ? 'to_scan' : 'closed'),
                'level'         => match (true) {
                    $pending => 'pending',
                    (bool) array_intersect($reasons, self::RED) => 'red',
                    $noData => 'no_data',
                    in_array('awaiting_receipt', $reasons, true) => 'pending',
                    default => $reasons ? 'amber' : 'ok',
                },
                'reasons'       => $reasons, // why it is not ok, the worst first
                'mode'          => $totalsOnly || ($noData && ! $counts['missing']) ? 'counts' : 'tracking',
                'from'          => $c > 0 ? self::iso($chapters[$c - 1]['cutoff']) : null,
                'to'            => self::iso($ch['cutoff']),
                'first_scan_at' => $ch['scans'] ? self::iso($scans[$ch['scans'][0]]['at']) : null,
                'last_scan_at'  => self::iso($lastScan),
                'scanned_by'    => implode(', ', array_unique(array_filter(array_map(fn ($s) => $scans[$s]['by'] ?? null, $ch['scans'])))) ?: null,
                'pickups'       => array_map(fn ($p, $own) => $own + ['id' => $p['id'], 'picked_up_at' => self::iso($p['at']), 'charged_count' => $p['charged_count'],
                    'charged_amount_cents' => $p['charged_amount_cents'], 'charged_derived' => $p['charged_derived'], 'gap_settled' => $p['gap_settled'] ?? null,
                    'gap_note' => $p['gap_note'] ?? null, 'note' => $p['note'], 'source' => $p['source']],
                    $ch['pickups'], self::perPickup($ch['pickups'], $rows, $own[$c], $notices, $duplicates, $pairs, $totalsOnly)),
                'visits'        => array_map(fn ($v) => array_diff_key($v, ['at' => 1, 'finished' => 1]), $visitsOf[$c] ?? []),
                'counts'        => $counts,
                'rows'          => $rows,
                'cutoff'        => $ch['cutoff'],
                'scan_ids'      => array_map(fn ($s) => $scans[$s]['id'], $ch['scans']),
            ];
            $laterPickupDone = $laterPickupDone || (! $isOpen && ! $pending);
        }
        ksort($out);

        return ['open' => array_pop($out), 'chapters' => $out];
    }

    /**
     * What each receipt of a chapter was for: the packages announced since the one before it. How many of those were scanned (found) and
     * which are missing only when they have numbers: scans cannot be split between receipts without them (found: null).
     */
    private static function perPickup(array $pickups, array $rows, array $own, array $notices, array $duplicates, array $pairs, bool $totalsOnly): array
    {
        $missing = $crossed = [];
        foreach ($rows as $r) {
            if ($r['status'] === 'missing') $missing[$r['notice']['id']] = $r['tracking'];
            if ($r['status'] === 'in_tijuana') $crossed[$r['notice']['id']] = true;
        }
        $out = [];
        $from = PHP_INT_MIN;
        foreach ($pickups as $p) {
            $mine = array_filter($own, fn ($n) => ! isset($duplicates[$n]) && $notices[$n]['at'] > $from && $notices[$n]['at'] <= $p['at']);
            $numbered = count(array_filter($mine, fn ($n) => $notices[$n]['key']));
            $out[] = [
                'announced' => count($mine),
                'found'     => ! $totalsOnly && $numbered * 2 > count($mine) ? count(array_filter($mine, fn ($n) => isset($pairs[$n]))) : null,
                'in_tijuana' => count(array_filter($mine, fn ($n) => isset($crossed[$notices[$n]['id']]))),
                'missing'   => array_values(array_filter(array_map(fn ($n) => $missing[$notices[$n]['id']] ?? null, $mine))),
            ];
            $from = $p['at'];
        }

        return $out;
    }

    /** Adds what each label can be compared by: 'main' (its number), 'numbers' (that one and the others printed), 'codes' (barcodes). */
    private static function readKeys(array &$scans): void
    {
        $key = fn ($v) => is_string($v) || is_int($v) ? MailboxNoticeText::key((string) $v) : '';
        foreach ($scans as &$scan) {
            $scan['main'] = $key($scan['tracking_number']);
            $scan['numbers'] = array_values(array_unique(array_filter([$scan['main'], ...array_map($key, array_values($scan['other_tracking'] ?? []))])));
            $scan['codes'] = array_values(array_unique(array_filter(array_map($key, array_values($scan['barcodes'] ?? [])))));
            $scan['readable'] = (bool) $scan['numbers'];
        }
    }

    private static function carrier(string $key): ?string
    {
        static $known = [];
        if (count($known) > 5000) $known = [];
        if (! array_key_exists($key, $known)) $known[$key] = MailboxNoticeText::trackingNumbers($key)[0]['carrier'] ?? null;

        return $known[$key];
    }

    /**
     * ONE PACKAGE PHOTOGRAPHED TWICE in a pickup: two labels that share a whole tracking number. Counts once, whatever each photo read.
     * @return array<int, int> extra scan index => the scan that stands for the package
     */
    private static function copies(array &$scans, array $chapters, array &$resolved): array
    {
        $copies = [];
        foreach ($chapters as $chapter) {
            $having = [];
            foreach ($chapter['scans'] as $s) {
                foreach (array_unique([...$scans[$s]['numbers'], ...$scans[$s]['codes']]) as $key) {
                    // 420 + ZIP is where it goes, not what it is
                    if (strlen($key) >= self::LONG_KEY && ! preg_match('/^420\d{9}$/', $key)) $having[$key][] = $s;
                }
            }
            $group = []; // scan => its package's scans
            foreach ($having as $key => $list) {
                $key = (string) $key;
                if (count($list) < 2 || ! ($carrier = self::carrier($key))) continue;
                // 12 or 15 digits in a barcode may be a product's: some label must give them as its number
                if (preg_match('/^(?:\d{12}|\d{15})$/', $key) && ! array_filter($list, fn ($s) => in_array($key, $scans[$s]['numbers'], true))) continue;
                // printed next to the label's own number of the same carrier: the master number of a shipment of several boxes
                $list = array_values(array_filter($list, fn ($s) => $key === $scans[$s]['main'] || in_array($key, $scans[$s]['codes'], true)
                    || $scans[$s]['main'] === '' || self::carrier($scans[$s]['main']) !== $carrier));
                foreach (array_slice($list, 1) as $s) {
                    $a = $group[$list[0]] ?? [$list[0]];
                    $b = $group[$s] ?? [$s];
                    if ($a === $b) continue;
                    foreach ($a as $x) foreach ($b as $y) if (self::twoBoxes($scans[$x], $scans[$y])) continue 3;
                    $all = [...$a, ...$b];
                    foreach ($all as $x) $group[$x] = $all;
                }
            }
            foreach ($group as $all) {
                // the photo a person already called the extra one never stands for the package; one with a number goes first
                usort($all, fn ($x, $y) => [($resolved['c'][$scans[$x]['id']]['reason'] ?? '') === 'duplicate', ! $scans[$x]['readable'], $x]
                    <=> [($resolved['c'][$scans[$y]['id']]['reason'] ?? '') === 'duplicate', ! $scans[$y]['readable'], $y]);
                $first = $all[0];
                foreach (array_slice($all, 1) as $x) {
                    $copies[$x] = $first;
                    $r = $resolved['c'][$scans[$x]['id']] ?? null;
                    if (! $scans[$first]['readable'] && $scans[$x]['readable']) {
                        $scans[$first] = ['readable' => true, 'tracking_number' => $scans[$x]['tracking_number'], 'other_tracking' => $scans[$x]['other_tracking']] + $scans[$first];
                    }
                    if ($r && $r['reason'] !== 'duplicate') $resolved['c'][$scans[$first]['id']] ??= $r; // settled on the other photo
                }
            }
        }

        return $copies;
    }

    /** Each label's barcode proves its own number, and they are two of one carrier: two boxes in one picture, not two pictures. */
    private static function twoBoxes(array $a, array $b): bool
    {
        return $a['main'] !== $b['main'] && in_array($a['main'], $a['codes'], true) && in_array($b['main'], $b['codes'], true)
            && self::carrier($a['main']) === self::carrier($b['main']);
    }

    /**
     * Pair notices with scans over the whole range. Adds each notice's 'key'.
     * @return array{0: array<int, array{0: int, 1: string, 2: string}>, 1: array<int, int>} notice index => [scan index, matched|probable,
     *         the label's number it was paired by]; repeated notice index => the notice that stands for the package
     */
    private static function match(array $scans, array &$notices, array $copies, array $resolved, bool $nearMisses): array
    {
        $scansByKey = $scansByTail = [];
        foreach ($scans as $s => $scan) {
            $s = $copies[$s] ?? $s;
            foreach (array_unique([...$scan['numbers'], ...$scan['codes']]) as $key) {
                if (strlen($key) < self::MIN_KEY) continue;
                $scansByKey[$key][$s] = $s;
                $scansByTail[substr($key, -self::MIN_KEY)][$s] ??= $key;
            }
        }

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

        // exact: nearest in time first, each scan once (one a person called an extra photo only if there is no other)
        $candidates = [];
        foreach ($times as $n => $ats) {
            foreach ($scansByKey[$notices[$n]['key']] ?? [] as $s) {
                $diff = min(array_map(fn ($at) => abs($at - $scans[$s]['at']), $ats));
                $extra = ($resolved['c'][$scans[$s]['id']]['reason'] ?? '') === 'duplicate';
                if ($diff <= self::MATCH_WINDOW) $candidates[] = [$extra, $diff, $n, $s];
            }
        }
        sort($candidates);
        $pairs = $taken = [];
        foreach ($candidates as [, , $n, $s]) {
            if (isset($pairs[$n]) || isset($taken[$s])) continue;
            $pairs[$n] = [$s, 'matched', $notices[$n]['key']];
            $taken[$s] = $n;
        }
        // THE OTHER NUMBER OF A LABEL that already has its notice (UPS and USPS on one box) is the same package. Only between two
        // carriers: two numbers of one carrier are a shipment of several boxes, and this one may be the box that never came.
        foreach ($candidates as [, , $n, $s]) {
            if (isset($pairs[$n]) || isset($duplicates[$n])) continue;
            if (self::carrier($notices[$n]['key']) !== self::carrier($notices[$taken[$s]]['key'])) $duplicates[$n] = $taken[$s];
        }

        // Only a guess from here on: a person confirms it, and a row a person settled as something else is not offered again.
        $free = function (int $n, int $s) use (&$pairs, &$taken, $duplicates, $resolved, $scans, $notices): bool {
            return ! isset($pairs[$n]) && ! isset($taken[$s]) && ! isset($duplicates[$n])
                && ($resolved['c'][$scans[$s]['id']]['reason'] ?? 'found') === 'found' && ($resolved['n'][$notices[$n]['id']]['reason'] ?? 'found') === 'found';
        };
        $close = fn (int $n, int $s) => abs($scans[$s]['at'] - $notices[$n]['at']) <= self::PROBABLE_WINDOW;

        // probable: the same ending, and nobody else near in time has it on either side (already matched ones count as somebody)
        foreach ($byTail as $tail => $group) {
            foreach ($group as $n) {
                $near = array_values(array_filter(array_keys($scansByTail[$tail] ?? []), fn ($s) => $close($n, $s)));
                if (count($near) !== 1 || ! $free($n, $near[0])) continue;
                if (count(array_filter($group, fn ($m) => $close($m, $near[0]))) !== 1) continue;
                $pairs[$n] = [$near[0], 'probable', $scansByTail[$tail][$near[0]]];
                $taken[$near[0]] = $n;
            }
        }

        // probable: one character misread, among what is left and with a single candidate on both sides
        if ($nearMisses) {
            $holes = fn (string $key) => array_map(fn ($i) => substr_replace($key, '*', $i, 1), range(0, strlen($key) - 1));
            $scansByHole = $options = $rivals = [];
            foreach ($scansByKey as $key => $list) {
                $key = (string) $key;
                if (strlen($key) < self::LONG_KEY || ! ($list = array_filter($list, fn ($s) => ! isset($taken[$s])))) continue;
                foreach ($holes($key) as $hole) foreach ($list as $s) $scansByHole[$hole][$s] = $key;
            }
            foreach (array_keys($times) as $n) {
                $key = $notices[$n]['key'];
                if (strlen($key) < self::LONG_KEY) continue;
                foreach ($holes($key) as $hole) {
                    foreach ($scansByHole[$hole] ?? [] as $s => $theirs) {
                        if ($theirs !== $key && $free($n, $s) && $close($n, $s)) $options[$n][$s] = $rivals[$s][$n] = $theirs;
                    }
                }
            }
            foreach ($options as $n => $list) {
                $s = array_key_first($list);
                if (count($list) === 1 && count($rivals[$s]) === 1) $pairs[$n] = [$s, 'probable', $list[$s]];
            }
        }

        return [$pairs, $duplicates];
    }

    /**
     * NOT SCANNED IN SAN DIEGO, BUT IT GOT TO TIJUANA (Alex, 2026-12-29: 43 of the first 142): the same whole number on a label Tijuana scanned
     * after the notice. San Diego's scans go first, and one label is one package. Never a guess.
     * @return array<int, array> notice index => the Tijuana scan
     */
    private static function inTijuana(array $scans, array $notices, array $pairs, array $duplicates): array
    {
        if (! $scans) return [];
        self::readKeys($scans);
        $byKey = [];
        foreach ($scans as $s => $scan) {
            foreach ([...$scan['numbers'], ...$scan['codes']] as $key) {
                if (strlen($key) >= self::MIN_KEY) $byKey[$key][$s] = $s;
            }
        }
        $candidates = [];
        foreach ($notices as $n => $notice) {
            if ($notice['key'] === '' || isset($pairs[$n]) || isset($duplicates[$n])) continue;
            foreach ($byKey[$notice['key']] ?? [] as $s) {
                $after = $scans[$s]['at'] - $notice['at'];
                if ($after >= 0 && $after <= self::MATCH_WINDOW) $candidates[] = [$after, $n, $s];
            }
        }
        sort($candidates);
        $found = $taken = [];
        foreach ($candidates as [, $n, $s]) {
            if (isset($found[$n]) || isset($taken[$s])) continue;
            $found[$n] = $scans[$s];
            $taken[$s] = true;
        }

        return $found;
    }

    /** @return array{0: array, 1: array<int, int>} chapters by cutoff (scans as indexes), and each scan's chapter index */
    private static function chapters(array $scans, array $pickups, array $visits = []): array
    {
        $chapters = [];
        $until = []; // a guided pickup is one session however long the pause in it: when its last label was scanned
        foreach ($scans as $scan) {
            if ($scan['visit_id'] ?? null) $until[$scan['visit_id']] = $scan['at'];
        }
        $visitOfPickup = array_column(array_filter($visits, fn ($v) => $v['pickup_id']), 'id', 'pickup_id');
        $sessionOfVisit = [];
        $going = 0;
        foreach ($scans as $s => $scan) {
            if (! $s || ($scan['at'] - $scans[$s - 1]['at'] > self::SESSION_GAP && $scan['at'] > $going)) {
                $chapters[] = ['key' => "s{$scan['id']}", 'cutoff' => $scan['at'], 'start' => $scan['at'], 'scans' => [], 'pickups' => []];
            }
            $chapters[count($chapters) - 1]['scans'][] = $s;
            if ($v = $scan['visit_id'] ?? null) {
                $going = max($going, $until[$v]);
                $sessionOfVisit[$v] = count($chapters) - 1;
            }
        }
        $sessions = count($chapters);
        $chapterOfPickup = [];
        foreach ($pickups as $k => $p) {
            // its scans come after it; scanned first and registered later only if that session has no pickup, or nothing else is near
            $before = $after = null;
            for ($i = 0; $i < $sessions; $i++) {
                $late = $chapters[$i]['start'] - $p['at'];
                if ($late >= 0 && $late <= self::PICKUP_AFTER) $after ??= $i;
                if ($late < 0 && $late >= -self::PICKUP_BEFORE) $before = $i;
            }
            $i = $sessionOfVisit[$visitOfPickup[$p['id']] ?? 0] // paid during a guided pickup: its scans are known
                ?? ($before !== null && ($after === null || ! $chapters[$before]['pickups']) ? $before : $after);
            if ($i === null) {
                $i = count($chapters);
                $chapters[] = ['key' => "p{$p['id']}", 'scans' => [], 'pickups' => []];
            }
            $chapters[$i]['pickups'][] = $p;
            $chapters[$i]['cutoff'] = $p['at']; // pickups come in time order: the latest one stays
            $chapterOfPickup[$k] = $i;
        }
        // a label scanned hours later is still of the pickup before it: a session without a pickup of its own joins that chapter
        for ($i = 0; $i < $sessions; $i++) {
            if ($chapters[$i]['pickups']) continue;
            foreach (array_reverse($pickups, true) as $k => $p) {
                $late = $chapters[$i]['start'] - $p['at'];
                if ($late < 0) continue;
                $to = $chapterOfPickup[$k];
                // never more than it was charged for (and one): the rest is another visit, whose receipt did not come
                $charged = array_map(fn ($x) => $x['charged_count'] ?? $x['charged_derived'], $chapters[$to]['pickups']);
                $known = ! in_array(null, $charged, true);
                $fits = $known && count($chapters[$to]['scans']) + count($chapters[$i]['scans']) <= array_sum($charged) + 1;
                // within a day; or days later, when nobody had scanned what a receipt charged
                if ($late <= self::PICKUP_AFTER ? ! $known || $fits : $fits && $late <= self::LATE_SCAN && $p['source'] === 'receipt' && ! $chapters[$to]['scans']) {
                    if (! $chapters[$to]['scans']) $chapters[$to]['key'] = $chapters[$i]['key'];
                    $chapters[$to]['scans'] = [...$chapters[$to]['scans'], ...$chapters[$i]['scans']];
                    $chapters[$i]['scans'] = [];
                }
                break;
            }
        }
        $chapters = array_values(array_filter($chapters, fn ($c) => $c['scans'] || $c['pickups']));
        usort($chapters, fn ($a, $b) => $a['cutoff'] <=> $b['cutoff']);
        $of = [];
        foreach ($chapters as $c => $chapter) {
            foreach ($chapter['scans'] as $s) $of[$s] = $c;
        }

        return [$chapters, $of];
    }

    /** The guided pickups of each chapter: where their scans are; without any, where their receipt is. Adds 'scanned' and 'over'. */
    private static function visitsOf(array $visits, array $scans, array $copies, array $chapters, array $chapterOfScan, int $now): array
    {
        if (! $visits) return [];
        $where = $packages = $byPickup = $of = [];
        foreach ($scans as $s => $scan) {
            if (! ($v = $scan['visit_id'] ?? null)) continue;
            $where[$v] ??= $chapterOfScan[$s];
            $packages[$v] = ($packages[$v] ?? 0) + (isset($copies[$s]) ? 0 : 1);
        }
        foreach ($chapters as $c => $chapter) {
            foreach ($chapter['pickups'] as $p) $byPickup[$p['id']] = $c;
        }
        foreach ($visits as $v) {
            $c = $where[$v['id']] ?? $byPickup[$v['pickup_id'] ?? 0] ?? null;
            if ($c === null) continue;
            $n = $packages[$v['id']] ?? 0;
            $finished = $v['finished'] ?? ($now - $v['at'] >= MailboxVisits::OPEN_FOR ? $v['at'] + MailboxVisits::OPEN_FOR : null);
            $of[$c][] = $v + ['scanned' => $n, 'over' => MailboxVisits::over($finished, $v['counted'], $v['left_count'], $n, $now, $v['shared'] ?? false)];
        }

        return $of;
    }

    /** How many packages these scans are: a second photo of one is not one more. Same shape as reconcile()'s scans. */
    public static function packages(array $scans): int
    {
        self::readKeys($scans);
        $resolved = ['n' => [], 'c' => []];

        return count($scans) - count(self::copies($scans, [['scans' => array_keys($scans)]], $resolved));
    }

    /** A person said "it is the same package" of this pair: "found", said when both were already here (not of a lone row, before). */
    private static function confirmed(array $notice, array $scan, array $resolved): ?array
    {
        foreach ([$resolved['c'][$scan['id']] ?? null, $resolved['n'][$notice['id']] ?? null] as $r) {
            if ($r && $r['reason'] === 'found' && $r['at'] >= max($notice['saved_at'] ?? 0, $scan['at'])) return $r;
        }

        return null;
    }

    private static function row(string $status, string $chapter, ?array $notice, ?array $scan, array $resolved, ?string $lateChapter = null, ?string $number = null, ?array $tijuana = null): array
    {
        $r = $status === 'probable' ? self::confirmed($notice, $scan, $resolved)
            : ($scan ? $resolved['c'][$scan['id']] ?? null : null) ?? ($notice ? $resolved['n'][$notice['id']] ?? null : null);
        // the number the pair was judged by, when it is a guess: the label may carry others
        $read = ($status === 'probable' ? $number : null) ?? (($scan['tracking_number'] ?? null) ?: (array_values($scan['other_tracking'] ?? [])[0] ?? null));
        if ($r && ! in_array($status, ['matched', 'late', 'duplicate_notice', 'duplicate_scan', 'in_tijuana'], true)) {
            $status = 'resolved';
        }

        return [
            // the pickup a late package did NOT come in shows its notice: its scan is a row of another chapter
            'id'             => $scan && ! $lateChapter ? "c{$scan['id']}" : "n{$notice['id']}",
            'status'         => $status,
            'tracking'       => ($scan['tracking_number'] ?? null) ?: ($notice['tracking_number'] ?? null) ?: $read,
            'carrier'        => $scan['carrier'] ?? $notice['carrier'] ?? null,
            'recipient_name' => $scan['recipient_name'] ?? null,
            'image_url'      => $scan['image_url'] ?? $tijuana['image_url'] ?? null,
            'notice'         => $notice ? ['id' => $notice['id'], 'received_at' => self::iso($notice['at']), 'text' => $notice['text'], 'tracking' => $notice['tracking_number']] : null,
            'scan'           => $scan ? ['id' => $scan['id'], 'created_at' => self::iso($scan['at']), 'tracking' => $read] : null,
            'tijuana'        => $tijuana ? ['id' => $tijuana['id'], 'created_at' => self::iso($tijuana['at'])] : null,
            'late_chapter'   => $lateChapter,
            'resolution'     => $r ? ['id' => $r['id'], 'reason' => $r['reason'], 'note' => $r['note'], 'by' => $r['by'], 'at' => self::iso($r['at'])] : null,
            'chapter_key'    => $chapter,
        ];
    }

    private static function counts(array $rows, array $chapter, array $resolved): array
    {
        $by = array_count_values(array_column($rows, 'status'));
        // packages, not photos: neither a second photo we recognised nor one a person called an extra
        $extra = count(array_filter($rows, fn ($r) => $r['scan'] && ! $r['late_chapter'] && ($r['status'] === 'duplicate_scan' || ($resolved['c'][$r['scan']['id']]['reason'] ?? '') === 'duplicate')));
        $scanned = count($chapter['scans']) - $extra;

        $known = array_filter(array_map(fn ($p) => $p['charged_count'] ?? $p['charged_derived'], $chapter['pickups']), fn ($v) => $v !== null);
        $receiptsMissing = count($chapter['pickups']) - count($known);
        // one receipt of two still missing: what is known is the least they charged. It already says something when it is over what was
        // scanned; below that the total is unknown.
        $charged = $known && (! $receiptsMissing || array_sum($known) > $scanned) ? array_sum($known) : null;
        $explained = count(array_filter($rows, fn ($r) => $r['status'] === 'resolved' && ! $r['scan'] && in_array($r['resolution']['reason'], self::EXPLAINS_CHARGE, true)))
            + array_sum(array_map(fn ($p) => $p['gap_settled'] ?? 0, $chapter['pickups'])) + ($by['in_tijuana'] ?? 0);

        return [
            // packages, not messages: a repeated notice is not one more. A late one counts where it was announced and where it came.
            'announced'   => count(array_filter($rows, fn ($r) => $r['notice'] && $r['status'] !== 'duplicate_notice')),
            'charged'     => $charged,
            'scanned'     => $scanned,
            'matched'     => $by['matched'] ?? 0,
            'missing'     => $by['missing'] ?? 0,
            'unannounced' => $by['unannounced'] ?? 0,
            'probable'    => $by['probable'] ?? 0,
            'late'        => $by['late'] ?? 0,
            'in_tijuana'  => $by['in_tijuana'] ?? 0,
            'duplicate'   => ($by['duplicate_notice'] ?? 0) + ($by['duplicate_scan'] ?? 0),
            'unreadable'  => ($by['unreadable_notice'] ?? 0) + ($by['unreadable_scan'] ?? 0),
            'resolved'    => $by['resolved'] ?? 0,
            // charged, not scanned, and nobody has said why
            'charged_gap'      => $charged === null ? 0 : max(0, $charged - $scanned - $explained),
            'receipts_missing' => $receiptsMissing,
        ];
    }

    /** Why a chapter is not right, the worst first. */
    private static function reasons(array $n, array $rows, bool $totalsOnly, bool $toScan, ?string $receipt): array
    {
        // the PO box announces and charges within a package of each other: when all that was charged is here, one notice more or less is nothing
        $arrived = $n['scanned'] + $n['in_tijuana'];
        $slack = $n['charged'] === $arrived ? 1 : 0;
        $diff = $n['announced'] - $n['late'] - $arrived;
        $is = ['missing' => $n['missing'] > 0, 'charged_gap' => $n['charged_gap'] > 0, 
            'not_scanned' => $toScan && ! ($n['in_tijuana'] && ! $n['missing'] && ! $n['charged_gap']), // all of it went straight to Tijuana: the next reason says so
            'charged_less' => $n['charged'] !== null && $n['charged'] < $n['scanned']];
        if (! $totalsOnly) {
            // announced and scanned can only differ here by rows that already say why (late, recent, repeated, settled)
            $is += ['unannounced' => $n['unannounced'] > ($diff === -1 ? $slack : 0), 'probable' => $n['probable'] > 0, 'unreadable' => $n['unreadable'] > 0];
        } else {
            // totals: packages that came in another pickup are explained, and so is each row a person settled
            $settled = array_filter($rows, fn ($r) => $r['status'] === 'resolved');
            $notices = count(array_filter($settled, fn ($r) => ! $r['scan']));
            $scans = count(array_filter($settled, fn ($r) => ! $r['notice'] && $r['resolution']['reason'] !== 'duplicate')); // an extra photo is already out of the total
            $is['announced_differs'] = abs($diff) > $slack && ($diff > $notices || $diff < -$scans);
        }

        $is['not_scanned_in_san_diego'] = $n['in_tijuana'] > 0;

        return [...array_keys(array_filter($is)), ...($receipt ? [$receipt] : [])];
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
                'probable'    => count(array_filter($flags, fn ($r) => $r['status'] === 'probable')),
                'charged_gap' => array_sum(array_map(fn ($c) => $c['level'] === 'pending' ? 0 : $c['counts']['charged_gap'], $recent['chapters'])),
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
                $ids = $isScan ? array_map(fn ($r) => $r['late_chapter'] ? null : $r['scan']['id'] ?? null, $c['rows']) : array_column($c['pickups'], 'id');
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

    /**
     * AT THE COUNTER: how many packages to ask for. some (count) | none | stopped: no notice for 3 PO box working days, or a pickup was paid
     * and none of it announced; then there is no number to give, he counts them. The same rule as the overview's own line.
     */
    public function waiting(?array $view = null): array
    {
        $now = now()->getTimestamp();
        $view ??= $this->between($now - self::FLAG_DAYS * self::DAY, $now);
        $n = $view['open']['counts']['announced'];
        $last = end($view['chapters']) ?: null;
        $notice = self::ts(DB::table('mailbox_notices')->max('received_at'));
        $missed = $n === 0 && $last && $last['level'] !== 'no_data' && $last['counts']['announced'] === 0 && $last['counts']['charged'] > 1;
        $stopped = $notice === null || $missed || $now >= MailboxAlerts::workingDaysAfter($notice, MailboxAlerts::NOTICE_DAYS);

        return ['state' => $stopped ? 'stopped' : ($n ? 'some' : 'none'), 'count' => $stopped || ! $n ? null : $n,
            'numbers' => $stopped ? [] : array_values(array_filter(array_map(fn ($r) => $r['status'] === 'duplicate_notice' ? null : $r['tracking'], $view['open']['rows'])))];
    }

    /**
     * In one look (one read): what waits, what is missing and how the last pickups went. $going: visits still open, whose pickup has no result yet.
     * done: false while it is being scanned with the everyday scanner, or nobody has scanned it yet. A package missing without a number is only counted (`missing_more`): charged and not here, or counted by hand and not found, before the receipt says it.
     */
    public function overview(array $going = [], int $last = 4): array
    {
        $now = now()->getTimestamp();
        $view = $this->between($now - self::FLAG_DAYS * self::DAY, $now);
        $waiting = $this->waiting($view);
        $missing = array_values(array_filter($this->flagged($view), fn ($r) => $r['status'] === 'missing'));
        $more = 0;
        $lines = [];
        foreach (array_reverse($view['chapters']) as $c) {
            if (array_intersect($going, array_column($c['visits'], 'id'))) continue;
            $n = $c['counts'];
            $done = $c['level'] !== 'pending' || $c['state'] === 'closed';
            // by numbers when there are any; else what was charged; else what he could not find
            $lost = ! $done ? 0 : max($n['missing'], $n['charged_gap'], $n['charged'] === null && $c['mode'] === 'counts' ? array_sum(array_column($c['visits'], 'left_count')) : 0);
            $more += $lost - ($done ? $n['missing'] : 0);
            if (count($lines) < $last) $lines[] = ['key' => $c['key'], 'started_at' => $c['first_scan_at'], 'at' => $c['last_scan_at'] ?? $c['to'], 'by' => $c['scanned_by'], 'announced' => $n['announced'], 'scanned' => $n['scanned'], 'missing' => $lost, 'done' => $done];
        }

        return ['waiting' => ['state' => $waiting['state'], 'count' => $waiting['count']],
            'missing' => array_map(fn ($r) => ['notice_id' => $r['notice']['id'], 'tracking' => $r['tracking'], 'carrier' => $r['carrier'], 'announced_at' => $r['notice']['received_at']], $missing),
            'missing_more' => $more, 'last' => $lines];
    }

    /** The chapters of the last days, oldest first, each with its rows (App\Services\MailboxAlerts). */
    public function recent(int $days): array
    {
        $now = now()->getTimestamp();

        return $this->between($now - $days * self::DAY, $now)['chapters'];
    }

    private function flagged(array $view): array
    {
        // still being scanned: nothing to act on yet. One that is ok has nothing either (one package more or less than announced)
        $done = array_filter(array_reverse($view['chapters']), fn ($c) => $c['level'] !== 'ok' && ($c['level'] !== 'pending' || $c['state'] === 'closed'));
        $rows = array_merge([], ...array_column($done, 'rows'));

        // a doubt between two pickups is listed once, with its scan
        return array_values(array_filter($rows, fn ($r) => in_array($r['status'], ['missing', 'probable', 'unannounced'], true) && ! $r['late_chapter']));
    }

    private static function chapter(array $c): array
    {
        unset($c['rows'], $c['cutoff'], $c['scan_ids']);

        return $c;
    }

    /** The chapters whose cutoff is in [from, to] (all loaded ones when $cut is false), matched against everything near them. */
    private function between(int $from, int $to, bool $cut = true): array
    {
        [$lo, $hi] = [gmdate('Y-m-d H:i:s', $from - self::MARGIN), gmdate('Y-m-d H:i:s', $to + self::MARGIN)];
        $list = fn ($json) => is_array($v = json_decode((string) $json, true)) ? $v : [];
        $guided = MailboxVisits::ready();

        $scans = DB::table('label_scans as s')->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.location', 'san_diego')->whereBetween('s.created_at', [$lo, $hi])
            ->get(['s.id', 's.created_at', 's.tracking_number', 's.other_tracking', 's.barcodes', 's.carrier', 's.recipient_name', 's.image_url', 'u.name', ...($guided ? ['s.visit_id'] : [])])
            ->map(fn ($s) => ['id' => (int) $s->id, 'at' => self::ts($s->created_at), 'tracking_number' => $s->tracking_number,
                'other_tracking' => $list($s->other_tracking), 'barcodes' => $list($s->barcodes), 'carrier' => $s->carrier,
                'recipient_name' => $s->recipient_name, 'image_url' => $s->image_url, 'by' => $s->name, 'visit_id' => (int) ($s->visit_id ?? 0) ?: null])->all();
        $tijuana = DB::table('label_scans')->where('location', 'tijuana')->whereBetween('created_at', [$lo, $hi])
            ->get(['id', 'created_at', 'tracking_number', 'other_tracking', 'barcodes', 'image_url'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'at' => self::ts($s->created_at), 'tracking_number' => $s->tracking_number,
                'other_tracking' => $list($s->other_tracking), 'barcodes' => $list($s->barcodes), 'image_url' => $s->image_url])->all();
        $notices = DB::table('mailbox_notices')->whereBetween('received_at', [$lo, $hi])
            ->get(['id', 'received_at', 'tracking_number', 'carrier', 'text', 'updated_at'])
            ->map(fn ($n) => ['id' => (int) $n->id, 'at' => self::ts($n->received_at), 'tracking_number' => $n->tracking_number,
                'carrier' => $n->carrier, 'text' => $n->text, 'saved_at' => self::ts($n->updated_at)])->all();
        $pickups = DB::table('mailbox_pickups')->whereBetween('picked_up_at', [$lo, $hi])
            ->get(['id', 'picked_up_at', 'charged_count', 'charged_amount_cents', 'currency', 'gap_settled', 'gap_note', 'note', 'source'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'at' => self::ts($p->picked_up_at), 'note' => $p->note, 'source' => $p->source, 'currency' => $p->currency,
                'gap_settled' => $p->gap_settled === null ? null : (int) $p->gap_settled, 'gap_note' => $p->gap_note,
                'charged_count' => $p->charged_count === null ? null : (int) $p->charged_count,
                'charged_amount_cents' => $p->charged_amount_cents === null ? null : (int) $p->charged_amount_cents])->all();
        $resolutions = DB::table('mailbox_resolutions as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->leftJoin('mailbox_notices as n', 'n.id', '=', 'r.notice_id')->leftJoin('label_scans as s', 's.id', '=', 'r.label_scan_id')
            ->where(fn ($q) => $q->whereBetween('n.received_at', [$lo, $hi])->orWhereBetween('s.created_at', [$lo, $hi]))
            ->get(['r.id', 'r.notice_id', 'r.label_scan_id', 'r.reason', 'r.note', 'r.updated_at', 'u.name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'notice_id' => (int) $r->notice_id ?: null, 'label_scan_id' => (int) $r->label_scan_id ?: null,
                'reason' => $r->reason, 'note' => $r->note, 'by' => $r->name, 'at' => self::ts($r->updated_at)])->all();

        $int = fn ($v) => $v === null ? null : (int) $v;
        $visits = ! $guided ? [] : DB::table('mailbox_visits as v')->leftJoin('users as u', 'u.id', '=', 'v.started_by')->whereBetween('v.started_at', [$lo, $hi])->orderBy('v.started_at')
            ->get(['v.*', 'u.name'])->map(fn ($v) => ['id' => (int) $v->id, 'at' => self::ts($v->started_at), 'finished' => self::ts($v->finished_at), 'by' => $v->name,
                'started_at' => self::iso(self::ts($v->started_at)), 'expected' => $int($v->expected), 'counted' => $int($v->counted), 'clerk_answer' => $v->clerk_answer,
                'scanning_at' => self::iso(self::ts($v->scanning_at)), 'finished_at' => self::iso(self::ts($v->finished_at)), 'result' => $v->result,
                'left_count' => $int($v->left_count), 'pickup_id' => $int($v->pickup_id), 'shared' => count($list($v->people)) > 1])->all();

        $view = self::reconcile($scans, $notices, $pickups, $resolutions, now()->getTimestamp(), self::ts(DB::table('mailbox_notices')->min('received_at')),
            (bool) config('mailbox.near_matches'), self::ts(DB::table('mailbox_pickups')->where('source', 'receipt')->min('picked_up_at')), $tijuana, $visits);
        // CLEAN START (Alex 2026-12-29: "start clean from today so that it's not messy for them"): pickups before it are not shown and tell nobody.
        // Nothing is deleted, and what was still waiting at the PO box is in the next pickup, whenever it was announced
        if ($start = config('mailbox.start_at')) {
            $start = Carbon::parse($start)->getTimestamp();
            $view['chapters'] = array_values(array_filter($view['chapters'], fn ($c) => $c['cutoff'] >= $start));
        }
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
