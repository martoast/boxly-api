<?php

namespace App\Services;

use App\Models\MailboxNotice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saves the PO box's messages as notices, one row per package (2026-12-28).
 *
 * The same message never becomes two notices: read again by its id it only fills in what was blank, and the same message coming
 * the other way (Suite stored it blank, the WhatsApp export has its text) is recognised by its minute and its words.
 */
class MailboxNoticeStore
{
    /** An export gives the minute, Suite the second it got the message: how far apart one message may look, in seconds. */
    private const BEFORE = 60;
    private const AFTER = 120;

    private array $insert = [];
    private array $sample = [];
    private int $updated = 0;

    /**
     * @param array $messages [{id, at: Carbon, text: ?string, media_url?: ?string, raw_type?: ?string, numbers: [{tracking, carrier}]}]
     * @return array{created: int, updated: int, sample: array} packages (rows), not messages
     */
    public function save(string $source, array $messages, bool $dryRun = false): array
    {
        $messages = $this->oneEach($messages);
        for ($try = 1; ; $try++) {
            [$this->insert, $this->sample, $this->updated] = [[], [], 0];
            DB::beginTransaction();
            try {
                $this->run($source, $messages);
                foreach (array_chunk($this->insert, 200) as $rows) {
                    MailboxNotice::insert($rows);
                }
                $dryRun ? DB::rollBack() : DB::commit();
                break;
            } catch (\Throwable $e) {
                DB::rollBack();
                // the same messages arrived twice at once: the second time around they are there, and only get filled in
                if (! $e instanceof UniqueConstraintViolationException || $try === 2) throw $e;
            }
        }

        return ['created' => count($this->insert), 'updated' => $this->updated, 'sample' => $this->sample];
    }

    /** A message given twice in one call is one message with everything either copy says. */
    private function oneEach(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            $m += ['media_url' => null, 'raw_type' => null];
            if ($old = $out[$m['id']] ?? null) {
                foreach (['text', 'media_url', 'raw_type'] as $f) $m[$f] = $old[$f] ?? $m[$f];
                $m['at'] = $old['at'];
                $m['numbers'] = [...$old['numbers'], ...$m['numbers']];
            }
            $m['numbers'] = array_values(collect($m['numbers'])->keyBy(fn ($n) => MailboxNoticeText::key($n['tracking']))->all());
            $out[$m['id']] = $m;
        }

        return array_values($out);
    }

    private function run(string $source, array $messages): void
    {
        $ids = [];
        foreach ($messages as $m) {
            $ids[] = (string) $m['id'];
            for ($i = 1; $i <= max(1, count($m['numbers'])); $i++) $ids[] = "{$m['id']}#{$i}";
        }
        $known = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (MailboxNotice::where('source', $source)->whereIn('external_id', $chunk)->orderBy('id')->get() as $row) {
                $known[$this->messageId($row)][] = $row;
            }
        }
        $twins = $this->twins($source, array_filter($messages, fn ($m) => ! isset($known[$m['id']])));

        foreach ($messages as $m) {
            $rows = $known[$m['id']] ?? null;
            if (! $rows && ($rows = $this->twinOf($m, $source, $twins)) && $source === 'whatsapp') {
                // imported first: from now on it goes by the id Suite knows it by
                foreach ($rows as $i => $row) $row->fill(['source' => $source, 'external_id' => count($rows) > 1 ? "{$m['id']}#" . ($i + 1) : $m['id']]);
            }
            $this->write($source, $m, $rows ?? []);
        }
    }

    /** Notices of the other channel around these messages, one entry per message, oldest first. */
    private function twins(string $source, array $messages): array
    {
        $other = ['whatsapp' => 'import', 'import' => 'whatsapp'][$source] ?? null;
        if (! $other || ! $messages) return [];
        $at = array_map(fn ($m) => $m['at']->getTimestamp(), $messages);
        $groups = [];
        foreach (MailboxNotice::where('source', $other)->whereBetween('received_at', [Carbon::createFromTimestampUTC(min($at) - self::AFTER), Carbon::createFromTimestampUTC(max($at) + self::AFTER)])
            ->orderBy('received_at')->orderBy('id')->get() as $row) {
            $groups[$this->messageId($row)][] = $row;
        }

        return array_values($groups);
    }

    /** The other channel's copy of this message: the same words or number, else (one of the two is blank) the nearest in time. */
    private function twinOf(array $m, string $source, array &$twins): ?array
    {
        $words = fn (?string $t) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $t));
        $keys = array_map(fn ($n) => MailboxNoticeText::key($n['tracking']), $m['numbers']);
        $blank = $words($m['text']) === '' && ! $keys;
        $best = null;
        foreach ($twins as $i => $rows) {
            // how much later Suite's copy is than the export's
            $late = ($rows[0]->received_at->getTimestamp() - $m['at']->getTimestamp()) * ($source === 'import' ? 1 : -1);
            if ($late < -self::BEFORE || $late > self::AFTER) continue;
            $theirs = array_filter(array_map(fn ($r) => $r->tracking_number ? MailboxNoticeText::key($r->tracking_number) : null, $rows));
            $theirBlank = $words($rows[0]->text) === '' && ! $theirs;
            $same = ! $blank && ! $theirBlank && ($words($m['text']) === $words($rows[0]->text) || array_intersect($keys, $theirs));
            if (! $same && ! $blank && ! $theirBlank) continue;
            $score = [$same ? 0 : 1, $late >= 0 ? $late : self::AFTER - $late];
            if (! $best || $score < $best[0]) $best = [$score, $i];
        }
        if (! $best) return null;
        $rows = $twins[$best[1]];
        unset($twins[$best[1]]);

        return $rows;
    }

    /** Fill the message's rows in and add the packages they do not have yet. What a row already says is never overwritten. */
    private function write(string $source, array $m, array $rows): void
    {
        $have = [];
        foreach ($rows as $row) {
            if ($row->tracking_number) $have[MailboxNoticeText::key($row->tracking_number)] = true;
        }
        $new = array_values(array_filter($m['numbers'], fn ($n) => ! isset($have[MailboxNoticeText::key($n['tracking'])])));
        foreach ($rows as $row) {
            if (! $row->tracking_number && $new) {
                $number = array_shift($new);
                $row->fill(['tracking_number' => $number['tracking'], 'carrier' => $number['carrier']]);
            }
            foreach (['text', 'media_url', 'raw_type'] as $f) $row->$f ??= $m[$f];
        }
        $create = $new ?: ($rows ? [] : [['tracking' => null, 'carrier' => null]]);
        $total = count($rows) + count($create);
        if ($rows && $create && ! str_contains($rows[0]->external_id, '#')) $rows[0]->external_id .= '#1'; // it was one package, now it is several

        foreach ($rows as $row) {
            if ($row->isDirty()) {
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
                'source' => $rowSource, 'external_id' => $total > 1 ? "{$base}#" . (count($rows) + $i + 1) : $base,
                'received_at' => $rows ? $rows[0]->received_at->format('Y-m-d H:i:s') : $m['at']->copy()->utc()->format('Y-m-d H:i:s'),
                'tracking_number' => $number['tracking'], 'carrier' => $number['carrier'], 'text' => $m['text'],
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

    private function messageId(MailboxNotice $row): string
    {
        return preg_replace('/#\d+$/', '', $row->external_id);
    }
}
