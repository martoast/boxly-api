<?php

namespace App\Jobs;

use App\Models\LabelScan;
use App\Models\User;
use App\Services\CustomerNameMatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

/**
 * SHADOW READ of one label scan by the LOCAL reader (2026-12-08): the photo (already in Spaces) + the phone's barcodes go to the
 * reader service (config services.label_reader), which returns the literal printed name + tracking; the name is matched HERE with
 * the label rule (strict + loose: two possible customers = ambiguous, never a pick). Stored on the row's shadow_* columns only —
 * nothing acts on them. Off unless LABEL_READER_SHADOW=true and a URL is set. Never throws.
 *
 * Reader contract: POST {url} {image_url, barcodes[]} (Bearer token) → {name: string|null, name_lines: [{text, score, source:
 * barcode_2d|ocr_anchor|ocr_line|ocr_join}] (ranked, optional), tracking, carrier, tracking_source, model, ms}.
 * Name rule (Neon, B2): a 2D-barcode name is the only one used; else `name` first; only if it names nobody, every line — and a
 * match only when exactly ONE customer comes out of all of them (2+ different = ambiguous: the card asks).
 */
class ShadowReadLabelScanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 60;

    public function __construct(public int $scanId)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('services.label_reader.shadow') && filled(config('services.label_reader.url'));
    }

    public function handle(): void
    {
        $scan = LabelScan::find($this->scanId);
        if (! $scan || ! $scan->image_url || ! self::enabled()) {
            return;
        }
        $t0 = microtime(true);
        try {
            $r = Http::withToken((string) config('services.label_reader.token'))->timeout(45)
                ->post(config('services.label_reader.url'), ['image_url' => $scan->image_url, 'barcodes' => $scan->barcodes ?? []]);
            if (! $r->successful()) throw new \RuntimeException('HTTP ' . $r->status());
            $out = $r->json() ?? [];
        } catch (\Throwable $e) {
            $scan->forceFill(['shadow_status' => 'failed', 'shadow_model' => substr($e->getMessage(), 0, 60), 'shadow_at' => now()])->saveQuietly();
            return;
        }
        [$name, $match] = self::pickName($out);
        $scan->forceFill([
            'shadow_name' => $name !== '' ? $name : null,
            'shadow_customer_id' => $match['user_id'],
            'shadow_status' => $match['status'],
            'shadow_tracking' => $out['tracking'] ?? null,
            'shadow_carrier' => isset($out['carrier']) ? substr((string) $out['carrier'], 0, 40) : null,
            'shadow_ms' => (int) ($out['ms'] ?? round((microtime(true) - $t0) * 1000)),
            'shadow_model' => isset($out['model']) ? substr((string) $out['model'], 0, 60) : null,
            'shadow_at' => now(),
        ])->saveQuietly();
    }

    /** The reader's name lines → [the line used, match] under the rule in the class comment. */
    public static function pickName(array $out): array
    {
        $lines = array_values(array_filter(is_array($out['name_lines'] ?? null) ? $out['name_lines'] : [], fn ($l) => is_array($l) && is_string($l['text'] ?? null) && trim($l['text']) !== ''));
        $best = is_string($out['name'] ?? null) ? trim($out['name']) : '';
        $twoD = collect($lines)->firstWhere('source', 'barcode_2d');
        if ($twoD) return [trim($twoD['text']), self::labelMatch($twoD['text'])];
        $first = self::labelMatch($best);
        if ($first['status'] !== 'none' || ! $lines) return [$best ?: null, $first];
        $hits = [];
        foreach (array_slice($lines, 0, 8) as $l) {
            $m = self::labelMatch($l['text']);
            if ($m['status'] === 'ambiguous') return [trim($l['text']), $m];
            if ($m['status'] === 'matched') $hits[$m['user_id']] = trim($l['text']);
        }
        if (count($hits) === 1) return [reset($hits), ['status' => 'matched', 'user_id' => array_key_first($hits)]];
        return [$best ?: null, ['status' => count($hits) ? 'ambiguous' : 'none', 'user_id' => null]];
    }

    /** The label rule: a match only when exactly ONE customer passes strict AND no other customer passes loose. */
    public static function labelMatch(?string $name): array
    {
        $name = CustomerNameMatch::stripLabelPrefix($name);
        if ($name === '') return ['status' => 'none', 'user_id' => null];
        $customers = User::where('role', User::ROLE_CUSTOMER)->get(['id', 'name']);
        $strict = $customers->filter(fn ($u) => CustomerNameMatch::expectMatches($u, ['name' => $name]))->pluck('id')->all();
        $loose = $customers->filter(fn ($u) => CustomerNameMatch::looseMatches($u, $name))->pluck('id')->all();
        $all = array_values(array_unique(array_merge($strict, $loose)));
        if (count($strict) === 1 && count($all) === 1) return ['status' => 'matched', 'user_id' => $strict[0]];
        return ['status' => count($all) ? 'ambiguous' : 'none', 'user_id' => null];
    }
}
