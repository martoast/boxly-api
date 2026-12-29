<?php

namespace App\Services;

use App\Models\MailboxNotice;
use App\Models\MailboxResolution;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saves the PO box's messages as notices, one row per package (2026-12-28).
 *
 * The same message never becomes two notices: read again by its id it only fills in what was blank, and the same message coming
 * the other way (Suite stored it blank, the WhatsApp export has its text) is recognised by its words, else by its place in time.
 */
class MailboxNoticeStore
{
    /**
     * What leaving a message without its pair costs, in seconds, first strict and then loose (see inOrder). An export that gives
     * seconds is first paired closely, so one message missing on a side does not push its neighbours along.
     */
    private const SKIP_CLOSE = 15;
    private const SKIP_FAR = 61;
    /** Rows from the reader on WhatsApp Web (2026-12-29): the same chat with its words, known to the second, seconds before or after Suite's blank copy. */
    public const WEB = 'web-';
    private const WEB_LEFT_OVER = 600;
    private const WEB_SETTLED = 180; // by then both copies are here: one still alone may have a slow twin
    /** Another time zone: how far the whole-hour shift is looked for, and how much of the export has to fit with it. */
    private const MAX_SHIFT = 14;

    private array $insert = [];
    private array $sample = [];
    private array $reopen = []; // notices that got (another) number: what was settled on them was about something else
    private int $reopened = 0;
    private int $updated = 0;
    private int $filled = 0;

    /**
     * @param array $messages [{id, at: Carbon, text: ?string, media_url?: ?string, raw_type?: ?string, numbers: [{tracking, carrier}]}]
     * @return array{created: int, updated: int, filled: int, left_blank: int, reopened: int, shift_hours: ?int, sample: array} packages
     *         (rows), not messages. filled: were blank, now have text or a number (part of updated). left_blank and shift_hours: only
     *         for an import, see leftBlank() and shiftHours().
     */
    public function save(string $source, array $messages, bool $dryRun = false, bool $web = false): array
    {
        $messages = $this->oneEach($messages);
        for ($try = 1; ; $try++) {
            [$this->insert, $this->sample, $this->reopen, $this->reopened, $this->updated, $this->filled] = [[], [], [], 0, 0, 0];
            [$leftBlank, $shift] = [0, null];
            DB::beginTransaction();
            try {
                $this->run($source, $messages);
                foreach (array_chunk($this->insert, 200) as $rows) {
                    MailboxNotice::insert($rows);
                }
                if ($web) $this->absorb($messages); // last: a blank notice goes to the message seconds away from it first
                foreach (array_chunk($this->reopen, 500) as $ids) {
                    $this->reopened += MailboxResolution::whereIn('notice_id', $ids)->delete();
                }
                if ($source === 'import' && ! $web && $messages) {
                    $leftBlank = $this->leftBlank($messages);
                    $shift = $this->shiftHours($messages);
                }
                $dryRun ? DB::rollBack() : DB::commit();
                break;
            } catch (\Throwable $e) {
                DB::rollBack();
                // the same messages arrived twice at once: the second time around they are there, and only get filled in
                if (! $e instanceof UniqueConstraintViolationException || $try === 2) throw $e;
            }
        }

        return ['created' => count($this->insert), 'updated' => $this->updated, 'filled' => $this->filled, 'left_blank' => $leftBlank,
            'reopened' => $this->reopened, 'shift_hours' => $shift, 'sample' => $this->sample];
    }

    /** A message given twice in one call is one message with everything either copy says. */
    private function oneEach(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            $m += ['media_url' => null, 'raw_type' => null];
            if (trim((string) $m['text']) === '') $m['text'] = null;
            if ($old = $out[$m['id']] ?? null) {
                // numbers that came without the words only count while there are no words
                $m['numbers'] = match (true) {
                    ($old['text'] === null) === ($m['text'] === null) => [...$old['numbers'], ...$m['numbers']],
                    $old['text'] !== null => $old['numbers'],
                    default => $m['numbers'],
                };
                foreach (['text', 'media_url', 'raw_type'] as $f) $m[$f] = $old[$f] ?? $m[$f];
                $m['at'] = $old['at'];
            }
            $m['numbers'] = array_values(collect($m['numbers'])->keyBy(fn ($n) => MailboxNoticeText::key($n['tracking']))->all());
            $out[$m['id']] = $m;
        }

        return array_values($out);
    }

    private function run(string $source, array $messages): void
    {
        $known = $this->known($source, array_map(fn ($m) => (string) $m['id'], $messages));
        $twins = $this->twins($source, array_values(array_filter($messages, fn ($m) => ! isset($known[$m['id']]))), $known);
        if ($source === 'whatsapp') $this->untangle($messages, $known);

        foreach ($messages as $m) {
            $rows = $known[$m['id']] ?? null;
            if (! $rows && ($rows = $twins[$m['id']] ?? null) && $source === 'whatsapp') {
                // imported first: from now on it goes by the id Suite knows it by
                foreach ($rows as $i => $row) $row->fill(['source' => $source, 'external_id' => count($rows) > 1 ? "{$m['id']}#" . ($i + 1) : $m['id']]);
            }
            $this->write($source, $m, $rows ?? []);
        }
    }

    /** @return array<string, array> message id => all its rows, by package */
    private function known(string $source, array $ids): array
    {
        $rows = [];
        $times = [];
        foreach (array_chunk($ids, 250) as $chunk) {
            foreach (MailboxNotice::where('source', $source)->whereIn('external_id', [...$chunk, ...array_map(fn ($id) => "{$id}#1", $chunk)])->get() as $row) {
                $rows[$row->id] = $row;
                if (str_ends_with($row->external_id, '#1')) $times[$row->received_at->format('Y-m-d H:i:s')] = true;
            }
        }
        // the other packages of a message have its time
        $wanted = array_flip($ids);
        foreach (array_chunk(array_keys($times), 500) as $chunk) {
            foreach (MailboxNotice::where('source', $source)->whereIn('received_at', $chunk)->where('external_id', 'like', '%#%')->get() as $row) {
                if (isset($wanted[$this->messageId($row)])) $rows[$row->id] ??= $row;
            }
        }
        ksort($rows);
        $known = [];
        foreach ($rows as $row) $known[$this->messageId($row)][] = $row;

        return $known;
    }

    // ---- the same message in the other channel -----------------------------------------------------

    /**
     * The other channel's copy of each message, for the whole batch at once: first the ones with the same words or number, then the
     * ones where a side is blank, one to one and in time order.
     * @param array $known the rows of this batch that were found by their id: nobody else's copy
     * @return array<string, array> message id => its rows
     */
    private function twins(string $source, array $messages, array $known): array
    {
        $other = ['whatsapp' => 'import', 'import' => 'whatsapp'][$source] ?? null;
        if (! $other || ! $messages) return [];
        $mine = array_map(fn ($m) => $this->side($m['at']->getTimestamp(), $m['text'], array_column($m['numbers'], 'tracking')) + ['id' => $m['id']], $messages);
        $at = array_column($mine, 'at');
        $theirs = array_map(fn ($rows) => $this->side($rows[0]->received_at->getTimestamp(), $rows[0]->text, array_map(fn ($r) => $r->tracking_number, $rows)) + ['rows' => $rows],
            $this->groups([$other], min($at) - 120, max($at) + 120));
        if ($source === 'import') {
            // an imported row that untangle() moved no longer has its own id, but it has its words
            foreach ($this->groups(['import'], min($at) - 120, max($at) + 120) as $rows) {
                if (isset($known[$this->messageId($rows[0])]) || $this->words($rows[0]->text) === '') continue;
                $theirs[] = $this->side($rows[0]->received_at->getTimestamp(), $rows[0]->text, []) + ['rows' => $rows];
            }
        }
        $byTime = fn ($a, $b) => $a['at'] <=> $b['at']; // stable: messages of one moment keep the order they were given in
        usort($mine, $byTime);
        usort($theirs, $byTime);

        $byMinute = [];
        foreach ($theirs as $j => $t) $byMinute[$t['minute']][] = $j;
        $same = [];
        foreach ($mine as $i => $m) {
            for ($minute = $m['minute'] - 1; $minute <= $m['minute'] + 1; $minute++) {
                foreach ($byMinute[$minute] ?? [] as $j) {
                    $t = $theirs[$j];
                    if (($m['words'] !== '' && $m['words'] === $t['words']) || array_intersect($m['keys'], $t['keys'])) {
                        $same[] = [abs($minute - $m['minute']), abs($t['at'] - $m['at']), $i, $j];
                    }
                }
            }
        }
        sort($same);
        $pairs = $used = [];
        foreach ($same as [, , $i, $j]) {
            if (isset($pairs[$i]) || isset($used[$j])) continue;
            $pairs[$i] = $j;
            $used[$j] = true;
        }

        $export = array_column($source === 'import' ? $mine : $theirs, 'at');
        // the reader's copy only pairs closely: its own blank may still be on its way, and a neighbour's is not its own
        $web = fn (string $id) => str_starts_with($id, self::WEB);
        $seconds = array_filter($export, fn ($t) => $t % 60 !== 0) || ($source === 'import' && $web((string) $mine[0]['id']))
            || array_filter($theirs, fn ($t) => $web($t['rows'][0]->external_id));
        foreach ($seconds ? [self::SKIP_CLOSE, self::SKIP_FAR] : [self::SKIP_FAR] as $skip) {
            $a = array_diff_key($mine, $pairs);
            $b = array_diff_key($theirs, array_flip($pairs));
            if ($skip === self::SKIP_FAR) {
                $a = array_filter($a, fn ($m) => ! $web((string) $m['id']));
                $b = array_filter($b, fn ($t) => ! $web($t['rows'][0]->external_id));
            }
            $pairs += $this->inOrder($a, $b, $seconds, $skip);
        }

        $out = [];
        foreach ($pairs as $i => $j) $out[$mine[$i]['id']] = $theirs[$j]['rows'];

        return $out;
    }

    /**
     * The reader sends the last messages again every time. One of its rows still alone after a few minutes, with one blank notice of
     * Suite's near it that nothing else explains: Meta was slow, they are the same message. The row takes the blank one's place.
     */
    private function absorb(array $messages): void
    {
        $ids = array_map(fn ($m) => (string) $m['id'], $messages);
        $alone = MailboxNotice::where('source', 'import')->whereIn('external_id', $ids)->where('received_at', '<=', now()->subSeconds(self::WEB_SETTLED))->orderBy('received_at')->orderBy('id')->get();
        if ($alone->isEmpty()) return;
        $blank = array_values(array_filter($this->groups(['whatsapp'], $alone->first()->received_at->getTimestamp() - self::WEB_LEFT_OVER, $alone->last()->received_at->getTimestamp() + self::WEB_LEFT_OVER),
            fn ($rows) => count($rows) === 1 && $rows[0]->text === null && ! $rows[0]->tracking_number));
        $mine = $alone->map(fn ($r) => $this->side($r->received_at->getTimestamp(), $r->text, [$r->tracking_number]))->all();
        $theirs = array_map(fn ($rows) => $this->side($rows[0]->received_at->getTimestamp(), null, []), $blank);
        $pairs = $this->inOrder($mine, $theirs, true, self::SKIP_FAR);
        // still one of each: Suite sends every message and so does the reader, so what is left over on both sides belongs together,
        // even when a slow copy made its neighbours swap (nearest first)
        $far = [];
        foreach (array_diff_key($mine, $pairs) as $i => $m) {
            foreach (array_diff_key($theirs, array_flip($pairs)) as $j => $t) {
                if (abs($m['at'] - $t['at']) <= self::WEB_LEFT_OVER) $far[] = [abs($m['at'] - $t['at']), $i, $j];
            }
        }
        sort($far);
        foreach ($far as [, $i, $j]) if (! isset($pairs[$i]) && ! in_array($j, $pairs, true)) $pairs[$i] = $j;
        foreach ($pairs as $i => $j) {
            $old = $blank[$j][0];
            $place = ['source' => 'whatsapp', 'external_id' => $old->external_id, 'raw_type' => $old->raw_type, 'media_url' => $old->media_url]; // it keeps its own moment: read again, it is found by it
            MailboxResolution::where('notice_id', $old->id)->delete(); // it was said of a notice without a number
            $old->delete();
            $alone[$i]->forceFill($place)->save();
        }
    }

    private function side(int $at, ?string $text, array $numbers): array
    {
        return ['at' => $at, 'minute' => intdiv($at, 60), 'words' => $this->words($text), 'keys' => array_map(MailboxNoticeText::key(...), array_filter($numbers))];
    }

    private function words(?string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $text));
    }

    /** Stored notices of that time, one entry per message, oldest first. */
    private function groups(array $sources, int $from, int $to): array
    {
        $groups = [];
        foreach (MailboxNotice::whereIn('source', $sources)->whereBetween('received_at', [Carbon::createFromTimestampUTC($from), Carbon::createFromTimestampUTC($to)])
            ->orderBy('received_at')->orderBy('id')->get() as $row) {
            $groups["{$row->source} {$this->messageId($row)}"][] = $row;
        }

        return array_values($groups);
    }

    /**
     * Pair two lists that are both in time order without ever crossing: the pairing that leaves fewest alone and lies closest in
     * time, a message left alone costing $skip. A pair is at most one minute of the clock apart, and says nothing contradictory
     * (one of the two is blank). Times count to the second when the export has them, else to the minute.
     * @return array<int, int> index in $mine => index in $theirs
     */
    private function inOrder(array $mine, array $theirs, bool $seconds, int $skip): array
    {
        $a = array_keys($mine);
        $b = array_keys($theirs);
        $gain = function (int $i, int $j) use ($mine, $theirs, $a, $b, $seconds, $skip): int {
            [$m, $t] = [$mine[$a[$i]], $theirs[$b[$j]]];
            if (($m['words'] !== '' && $t['words'] !== '') || ($m['keys'] && $t['keys'])) return 0;

            return max(0, 2 * $skip - ($seconds ? abs($m['at'] - $t['at']) : 60 * abs($m['minute'] - $t['minute'])));
        };
        // best[i][j]: the most that can be gained with the first i of mine and the first j of theirs. Kept only for the j a message
        // reaches (its minute and the two beside it): before them it adds nothing, after them nothing changes.
        $lo = $hi = 0;
        $rows = [[0, 0, [0]]]; // [first j, last j, values]
        $value = function (int $i, int $j) use (&$rows): int {
            [$from, $to, $v] = $rows[$i];

            return $v[min($j, $to) - $from];
        };
        for ($i = 1; $i <= count($a); $i++) {
            $minute = $mine[$a[$i - 1]]['minute'];
            while ($lo < count($b) && $theirs[$b[$lo]]['minute'] < $minute - 1) $lo++;
            $hi = max($hi, $lo);
            while ($hi < count($b) && $theirs[$b[$hi]]['minute'] <= $minute + 1) $hi++;
            $v = [$value($i - 1, $lo)];
            for ($j = $lo + 1; $j <= $hi; $j++) {
                $g = $gain($i - 1, $j - 1);
                $v[] = max($value($i - 1, $j), end($v), $g ? $value($i - 1, $j - 1) + $g : 0);
            }
            $rows[] = [$lo, $hi, $v];
        }
        $pairs = [];
        $j = count($b);
        for ($i = count($a); $i > 0; $i--) {
            $j = min($j, $rows[$i][1]);
            while ($j > $rows[$i][0]) {
                $best = $value($i, $j);
                if ($best === $value($i - 1, $j)) break; // this one stays alone
                if ($best === $value($i, $j - 1)) {
                    $j--;
                    continue;
                }
                $pairs[$a[$i - 1]] = $b[--$j];
                break;
            }
        }

        return $pairs;
    }

    /**
     * An export only gives the minute: inside a burst its words may have been put on the neighbouring message. When Suite sends the
     * words itself they are the truth, so the two messages exchange their ids and every package stays once.
     */
    private function untangle(array $messages, array &$known): void
    {
        $wrong = array_filter($messages, function ($m) use ($known) {
            $row = $known[$m['id']][0] ?? null;

            // still blank: its words may be on the neighbour (only a number tells, "package received" is everybody's words)
            return $row && $m['text'] !== null && ($row->text === null ? $m['numbers'] : $row->text_from_export && $this->words($row->text) !== $this->words($m['text']));
        });
        if (! $wrong) return;
        $at = array_map(fn ($m) => $known[$m['id']][0]->received_at->getTimestamp(), $wrong);
        $byWords = []; // near messages by what they say, as the objects write() works on
        foreach ($this->groups(['whatsapp', 'import'], min($at) - 120, max($at) + 120) as $rows) {
            if (! $rows[0]->text_from_export) continue; // Suite said it itself: it is where it belongs
            if ($rows[0]->source === 'whatsapp') $rows = $known[$this->messageId($rows[0])] ?? $rows;
            $byWords[$this->words($rows[0]->text)][] = $rows;
        }
        foreach ($wrong as $m) {
            $rows = $known[$m['id']];
            $words = $this->words($m['text']);
            if ($this->words($rows[0]->text) === $words) continue; // an exchange before this one already put it right
            foreach ($byWords[$words] ?? [] as $theirs) {
                if (abs($theirs[0]->received_at->getTimestamp() - $rows[0]->received_at->getTimestamp()) > 120) continue;
                [$mine, $other] = array_map(fn ($r) => ['source' => $r->source, 'id' => $this->messageId($r), 'at' => $r->received_at], [$rows[0], $theirs[0]]);
                foreach ([...$rows, ...$theirs] as $row) $row->forceFill(['external_id' => "moving-{$row->id}"])->save(); // the ids are unique
                // an imported row's id is made of its words: with others it needs another one
                $this->moveTo($rows, $other['source'] === 'import' ? ['id' => "moved-{$rows[0]->id}"] + $other : $other);
                $this->moveTo($theirs, $mine);
                $known[$m['id']] = $theirs;
                if ($other['source'] === 'whatsapp' && isset($known[$other['id']])) $known[$other['id']] = $rows;
                break;
            }
        }
    }

    private function moveTo(array $rows, array $place): void
    {
        foreach ($rows as $i => $row) {
            $row->forceFill(['source' => $place['source'], 'external_id' => count($rows) > 1 ? "{$place['id']}#" . ($i + 1) : $place['id'], 'received_at' => $place['at']])->save();
        }
    }

    // ---- writing ---------------------------------------------------------------------------------

    /** Fill the message's rows in and add the packages they do not have yet. What a row already says is never overwritten. */
    private function write(string $source, array $m, array $rows): void
    {
        $numbers = collect($m['numbers'])->keyBy(fn ($n) => MailboxNoticeText::key($n['tracking']))->all();
        $hadText = (bool) array_filter($rows, fn ($r) => $r->text !== null);
        if ($hadText && $m['text'] === null) $numbers = []; // guessed without the words, and we have the words
        $have = [];
        $before = [];
        foreach ($rows as $row) {
            $before[$row->id] = [$row->text, $row->tracking_number];
            if (! $row->tracking_number) continue;
            $key = MailboxNoticeText::key($row->tracking_number);
            if ($m['text'] !== null && ! $hadText && ! isset($numbers[$key])) {
                $row->fill(['tracking_number' => null, 'carrier' => null]); // came without the words, and the words do not say it
            } else {
                $have[$key] = true;
            }
        }
        $new = array_values(array_diff_key($numbers, $have));
        foreach ($rows as $row) {
            if (! $row->tracking_number && $new) {
                $number = array_shift($new);
                $row->fill(['tracking_number' => $number['tracking'], 'carrier' => $number['carrier']]);
            }
            if ($row->text === null && $m['text'] !== null) $row->text_from_export = $source === 'import';
            foreach (['text', 'media_url', 'raw_type'] as $f) $row->$f ??= $m[$f];
        }
        // a package only the guess had: its row goes, unless it is the message's last one
        $keep = array_filter($rows, fn ($r) => $r->tracking_number || $before[$r->id][1] === null) ?: array_slice($rows, 0, 1);
        foreach ($rows as $row) {
            if (in_array($row, $keep, true)) continue;
            $this->reopened += MailboxResolution::where('notice_id', $row->id)->delete();
            $row->delete();
            $this->updated++;
        }
        $rows = array_values($keep);
        // a message is found by its first package: that one is always "#1"
        if ($rows && preg_match('/#(?!1$)\d+$/', $rows[0]->external_id)) $rows[0]->external_id = $this->messageId($rows[0]) . '#1';

        $create = $new ?: ($rows ? [] : [['tracking' => null, 'carrier' => null]]);
        if ($rows && $create && ! str_contains($rows[0]->external_id, '#')) $rows[0]->external_id .= '#1'; // it was one package, now it is several
        $last = max([0, ...array_map(fn ($r) => (int) (explode('#', $r->external_id)[1] ?? 0), array_filter($rows, fn ($r) => preg_match('/#\d+$/', $r->external_id)))]);

        foreach ($rows as $row) {
            if ($row->isDirty()) {
                [$text, $number] = $before[$row->id];
                if ($row->tracking_number !== $number) $this->reopen[] = $row->id;
                if ($text === null && $number === null && ($row->text !== null || $row->tracking_number)) $this->filled++;
                $row->save();
                $this->updated++;
                $this->remember('updated', $row->only(['tracking_number', 'carrier', 'text']) + ['received_at' => $row->received_at]);
            }
        }
        // rows of the other channel keep its ids: a package added to them is numbered after them
        $rowSource = $rows ? $rows[0]->source : $source;
        $base = $rows ? $this->messageId($rows[0]) : $m['id'];
        foreach ($create as $i => $number) {
            $row = [
                'source' => $rowSource, 'external_id' => $rows || count($create) > 1 ? "{$base}#" . ($last + $i + 1) : $base,
                'received_at' => $rows ? $rows[0]->received_at->format('Y-m-d H:i:s') : $m['at']->copy()->utc()->format('Y-m-d H:i:s'),
                'tracking_number' => $number['tracking'], 'carrier' => $number['carrier'], 'text' => $m['text'], 'text_from_export' => $source === 'import',
                'media_url' => $m['media_url'], 'raw_type' => $m['raw_type'], 'created_at' => now(), 'updated_at' => now(),
            ];
            $this->insert[] = $row;
            $this->remember('created', ['received_at' => Carbon::parse($row['received_at'], 'UTC')] + $row);
        }
    }

    private function remember(string $action, array $row): void
    {
        if (count($this->sample) >= 20) return;
        $this->sample[] = ['action' => $action, 'received_at' => $row['received_at']->copy()->utc()->toIso8601ZuluString(),
            'tracking' => $row['tracking_number'], 'carrier' => $row['carrier'], 'text' => Str::limit((string) $row['text'], 300) ?: null];
    }

    // ---- did the export cover everything? ----------------------------------------------------------

    private function blanks(array $messages, int $around)
    {
        $at = array_map(fn ($m) => $m['at']->getTimestamp(), $messages);

        return MailboxNotice::where('source', 'whatsapp')->whereNull('text')->whereNull('tracking_number')
            ->whereBetween('received_at', [Carbon::createFromTimestampUTC(min($at) - $around), Carbon::createFromTimestampUTC(max($at) + $around)]);
    }

    /** Suite's blank notices of the export's dates that are still blank. */
    private function leftBlank(array $messages): int
    {
        return $this->blanks($messages, 60)->count();
    }

    /**
     * The export was read in the wrong time zone when what it created would fall on the blank notices, moved by whole hours.
     * @return int|null hours to add to the export's times, or null when nothing suggests it
     */
    private function shiftHours(array $messages): ?int
    {
        if (! $this->insert) return null;
        $blank = $this->blanks($messages, self::MAX_SHIFT * 3600 + 60)->pluck('received_at')->map(fn ($t) => intdiv($t->getTimestamp(), 60))->countBy()->all();
        $made = collect($this->insert)->where('source', 'import')->unique(fn ($r) => $this->baseId($r['external_id']))
            ->map(fn ($r) => intdiv(Carbon::parse($r['received_at'], 'UTC')->getTimestamp(), 60))->countBy()->all();
        $total = min(array_sum($blank), array_sum($made));
        $best = [0, null];
        foreach (range(1, self::MAX_SHIFT) as $h) {
            foreach ([$h, -$h] as $shift) {
                $left = $blank;
                $fits = 0;
                foreach ($made as $minute => $count) {
                    foreach ([0, 1, -1] as $d) {
                        $take = min($count, $left[$minute + $shift * 60 + $d] ?? 0);
                        if ($take) $left[$minute + $shift * 60 + $d] -= $take;
                        $count -= $take;
                        $fits += $take;
                    }
                }
                if ($fits > $best[0]) $best = [$fits, $shift];
            }
        }

        // two that fit may be chance in a busy chat: at least half of what is left over has to, and more than were filled as it is
        return $best[0] >= 2 && $best[0] * 2 >= $total && $best[0] > $this->filled ? $best[1] : null;
    }

    private function messageId(MailboxNotice $row): string
    {
        return $this->baseId($row->external_id);
    }

    private function baseId(string $externalId): string
    {
        return preg_replace('/#\d+$/', '', $externalId);
    }
}
