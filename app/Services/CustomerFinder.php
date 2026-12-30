<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * FINDING THE CUSTOMER A WRITTEN NAME MEANS (2026-12-08, Alex: "getting stuck on the customer finding ruins everything").
 * Two steps, measured on the 185 person-checked gold labels and 892 past confirmed scans:
 *
 *  1. RETRIEVE — never stopped by a confusion. Each written word is compared to each customer word (and two of them run together:
 *     "mataflores"), after Spanish sound folding, with an edit distance where print/OCR confusions are cheap (h/n, rn/m, o/0, l/1,
 *     i/l, s/5, b/8, e/c, a/o …) and a swap counts half; the LAST word may be cut off at the label edge ("ARMANDO AN"). Words in
 *     any order; rare words weigh more than common ones (Irigoyen over Garcia). Only customers sharing trigrams with a written word
 *     are scored (an index over folded words), so ~1,800 customers cost milliseconds.
 *  2. DECIDE — a pick only when it is the one: a strong score with no close rival; several close accounts with ONE phone are one
 *     person (their main account: most orders); an EMPTY account (no orders, no address) never wins over a real one that could
 *     also be the person — the real one is picked when it is the only one, else a person is asked.
 *
 * Gold (155 labels with a known customer), automatic picks right / wrong: perfect read 124 / 0, the AI's real reads 106 / 0 (+1 that
 * was another package's label in the photo), one OCR confusion per name 123 / 0; the old rule: 99 / 85 / 86. Threshold robust:
 * 0.82–0.90 all 0 wrong.
 */
class CustomerFinder
{
    const T = 0.86;      // a sure score
    const M = 0.10;      // "close" rivals
    const W = 0.20;      // a real account this close to an empty top one beats it
    const KEEP = 0.72;   // a word counts as matched
    const STOP = ['boxly', 'fgm', 'fmg', 'de', 'del', 'la', 'las', 'los', 'y', 'da', 'do', 'dos', 'the', 'ta', 'to', 'attn', 'ship'];
    const CONF = ['hn', 'mn', 'o0', 'l1', 'il', 'i1', 's5', 'b8', 'uv', 'ce', 'oq', 'gq', 'co', 'ao', 'ae', 'nr', 'ft', 'ij', 'kx', 'do', 'vy', 'bp'];

    private array $users = [];   // id => ['id', 'name', 'phone10', 'city', 'orders', 'address', 'toks']
    private array $tri = [];     // trigram => [id => true]
    private array $df = [];
    private int $n = 0;
    private array $simCache = [];
    private static ?array $conf = null;

    /** Customers with id, name, phone, orders_count, street, postal_code (CustomerFinder::customers()). */
    public function __construct(iterable $customers)
    {
        foreach ($customers as $u) {
            $t = self::toks((string) $u->name);
            if (! $t) continue;
            $this->users[$u->id] = ['id' => (int) $u->id, 'name' => $u->name, 'toks' => $t,
                'phone10' => substr(preg_replace('/\D+/', '', (string) $u->phone), -10),
                'city' => ($u->municipio ?? null) ?: ($u->estado ?? null), 'orders' => (int) ($u->orders_count ?? 0), 'address' => (bool) (($u->street ?? null) && ($u->postal_code ?? null))];
            foreach (array_unique($t) as $w) $this->df[$w] = ($this->df[$w] ?? 0) + 1;
            foreach (self::units($t) as $w) foreach (self::grams($w) as $g) $this->tri[$g][$u->id] = true;
        }
        $this->n = count($this->users);
    }

    /**
     * The finder for the current customer list, built once and kept (cache, 10 min): rebuilt when a customer is added or changed
     * (count + newest updated_at + orders count in the key), so the order/address signals stay fresh.
     */
    public static function shared(): self
    {
        // once per request (a scan matches up to 160 lines): the "has the list changed?" check runs at most once a minute per app
        if (app()->bound('customer-finder.at') && time() - app('customer-finder.at') < 60 && app()->bound(app('customer-finder.key'))) {
            return app(app('customer-finder.key'));
        }
        app()->instance('customer-finder.at', time());
        // the list's version in ONE query (customers + orders, which change who has orders)
        $sql = "COUNT(*) c, MAX(updated_at) u, SUM(id) s, SUM(LENGTH(name)) l";
        try {
            $v = \Illuminate\Support\Facades\DB::table('users')->where('role', User::ROLE_CUSTOMER)->selectRaw($sql . ', (SELECT COUNT(*) FROM orders) o')->first();
        } catch (\Throwable $e) { // no orders table (some tests)
            $v = \Illuminate\Support\Facades\DB::table('users')->where('role', User::ROLE_CUSTOMER)->selectRaw($sql)->first();
        }
        $key = 'customer-finder:v4:' . md5(($v->c ?? 0) . '|' . ($v->u ?? '') . '|' . ($v->s ?? 0) . '|' . ($v->l ?? 0) . '|' . ($v->o ?? 0));
        // held by THIS app instance (one per request / job / test) — a process-wide static outlived its data in a long-running worker
        if (app()->bound($key)) return app($key);
        $build = function () {
            $f = new self(self::customers());
            return ['users' => $f->users, 'tri' => $f->tri, 'df' => $f->df, 'n' => $f->n];
        };
        if (config('cache.default') === 'array') {
            $data = \Illuminate\Support\Facades\Cache::store('array')->remember($key, 600, $build); // tests
        } else {
            // a PHP file per version: opcache keeps it compiled in shared memory, so loading the index costs ~nothing (the API runs
            // every request as a fresh script — reading and unserializing a few MB from the file cache took ~80 ms per search).
            // A new customer list = a new file name, so opcache (no timestamp checks) never serves an old one.
            $dir = storage_path('framework/cache');
            $path = $dir . '/customer-finder-' . md5($key) . '.php';
            if (! is_file($path)) {
                $tmp = $path . '.' . getmypid() . '.tmp';
                file_put_contents($tmp, '<?php return ' . var_export($build(), true) . ';');
                rename($tmp, $path); // atomic: a worker never includes half a file
                foreach (glob($dir . '/customer-finder-*.php') ?: [] as $old) if ($old !== $path && filemtime($old) < time() - 600) @unlink($old);
            }
            $data = require $path;
        }
        $f = new self([]);
        [$f->users, $f->tri, $f->df, $f->n] = [$data['users'], $data['tri'], $data['df'], $data['n']];
        if (app()->bound('customer-finder.key')) app()->forgetInstance(app('customer-finder.key')); // the previous list's index
        app()->instance('customer-finder.key', $key);
        app()->instance($key, $f);
        return $f;
    }

    /** Customers whose phone ends with (best) or contains these digits: ids, best first. */
    public function byPhone(string $digits, int $k = 20): array
    {
        $end = $in = [];
        foreach ($this->users as $id => $u) {
            if ($u['phone10'] === '') continue;
            if (str_ends_with($u['phone10'], substr($digits, -10))) $end[] = $id; elseif (str_contains($u['phone10'], $digits)) $in[] = $id;
        }
        return array_slice(array_merge($end, $in), 0, $k);
    }

    /** The customer a user id is, as the finder knows it (name, phone10, orders, address). */
    public function user(int $id): ?array
    {
        return $this->users[$id] ?? null;
    }

    public static function customers()
    {
        return User::where('role', User::ROLE_CUSTOMER)->withCount('orders')->get(['id', 'name', 'phone', 'email', 'street', 'postal_code', 'municipio', 'estado']);
    }

    /** Words of a written name: label prefix (BOXLY and its misreads, FGM) off, accents off, filler words off. */
    public static function toks(string $s): array
    {
        $s = preg_replace('/^\W*(b[o0]x[l1i]y|b[o0]ky|b[o0]dy|fgm|fmg)\b/i', '', Str::ascii($s));
        return array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower((string) $s), -1, PREG_SPLIT_NO_EMPTY), fn ($w) => ! in_array($w, self::STOP, true)));
    }

    private static function units(array $t): array
    {
        $u = $t;
        for ($i = 0; $i + 1 < count($t); $i++) $u[] = $t[$i] . $t[$i + 1];
        return $u;
    }

    private static function grams(string $w): array
    {
        $f = CustomerNameMatch::fold($w);
        $p = '^' . $f . '$';
        $g = [];
        for ($i = 0; $i + 3 <= strlen($p); $i++) $g[substr($p, $i, 3)] = true;
        if (strlen($w) >= 2) $g['^' . substr($f, 0, 2)] = true;
        return array_keys($g);
    }

    private function idf(string $t): float
    {
        return log(($this->n + 1) / (($this->df[$t] ?? 0) + 1)) + 1;
    }

    /** Edit distance with cheap print/OCR confusions, a swap at half, and "rn" ⇄ "m". */
    private static function wdist(string $a, string $b): float
    {
        self::$conf ??= array_fill_keys(array_merge(self::CONF, array_map('strrev', self::CONF)), true);
        $n = strlen($a); $m = strlen($b); $d = [];
        for ($i = 0; $i <= $n; $i++) $d[$i][0] = (float) $i;
        for ($j = 0; $j <= $m; $j++) $d[0][$j] = (float) $j;
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $ca = $a[$i - 1]; $cb = $b[$j - 1];
                $sub = $ca === $cb ? 0 : (isset(self::$conf[$ca . $cb]) ? 0.35 : 1);
                $v = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $sub);
                if ($i > 1 && $j > 1 && $ca === $b[$j - 2] && $a[$i - 2] === $cb) $v = min($v, $d[$i - 2][$j - 2] + 0.5);
                if ($i > 1 && substr($a, $i - 2, 2) === 'rn' && $cb === 'm') $v = min($v, $d[$i - 2][$j - 1] + 0.35);
                if ($j > 1 && substr($b, $j - 2, 2) === 'rn' && $ca === 'm') $v = min($v, $d[$i - 1][$j - 2] + 0.35);
                $d[$i][$j] = $v;
            }
        }
        return $d[$n][$m];
    }

    /** A written word vs a customer word, 0..1. */
    private function tsim(string $q, string $c, bool $last): float
    {
        $k = $q . '|' . $c . '|' . (int) $last;
        if (isset($this->simCache[$k])) return $this->simCache[$k];
        if ($q === $c) return $this->simCache[$k] = 1.0;
        $fq = CustomerNameMatch::fold($q); $fc = CustomerNameMatch::fold($c);
        if ($fq === $fc) return $this->simCache[$k] = 0.97;
        if ($last && strlen($q) >= 2 && str_starts_with($c, $q)) return $this->simCache[$k] = 0.85; // cut off at the label edge
        if (strlen($q) < 3 || strlen($c) < 3) return $this->simCache[$k] = 0.0;
        $best = 0.0;
        foreach ([[$q, $c], [$fq, $fc]] as [$x, $y]) {
            $L = max(strlen($x), strlen($y));
            if ($L) $best = max($best, 1 - self::wdist($x, $y) / $L);
        }
        return $this->simCache[$k] = $best;
    }

    /** [score 0..1, words matched] of written words $q for one customer. */
    private function score(array $q, array $u, bool $typed = false): array
    {
        $ct = $u['toks'];
        $units = self::units($ct);
        $used = []; $num = $den = 0.0; $matched = 0;
        foreach ($q as $i => $w) {
            $best = 0.0; $bu = null;
            foreach ($units as $k => $cu) {
                $s = $this->tsim($w, $cu, $typed || $i === count($q) - 1); // typed: any word may be just its start ("fab pe")
                if ($s > $best) { $best = $s; $bu = $k; }
            }
            $wi = ($bu !== null && $best >= self::KEEP) ? $this->idf($units[$bu]) : $this->idf($w);
            $den += $wi;
            if ($best >= self::KEEP) { $num += $wi * $best; $matched++; if ($bu < count($ct)) $used[$bu] = true; }
        }
        $qcov = $den ? $num / $den : 0;
        $cden = array_sum(array_map(fn ($t) => $this->idf($t), $ct));
        $ccov = $cden ? array_sum(array_map(fn ($k) => $this->idf($ct[$k]), array_keys($used))) / $cden : 0;
        $first = $this->tsim($q[0], $ct[0], false) >= 0.85 ? 1.0 : 0.0;
        return [0.70 * $qcov + 0.20 * $ccov + 0.10 * $first, $matched];
    }

    /** The customers a written name could be, best first: [[score, user], …]. `$typed` = a person typing (every word may be a start). */
    public function rank(string $text, int $k = 8, bool $typed = false): array
    {
        $q = self::toks($text);
        if (! $q) return [];
        // pre-score: for each written word, the share of its pieces (trigrams) a customer has — length-fair (long names don't win
        // by having more pieces); then only the best 50 are scored in full
        $hits = []; $raw = [];
        foreach (self::units($q) as $w) {
            $gs = self::grams($w);
            $per = [];
            foreach ($gs as $g) foreach ($this->tri[$g] ?? [] as $id => $_) $per[$id] = ($per[$id] ?? 0) + 1;
            foreach ($per as $id => $c) { $hits[$id] = ($hits[$id] ?? 0) + $c / count($gs); $raw[$id] = ($raw[$id] ?? 0) + $c; }
        }
        arsort($hits);
        $out = [];
        foreach (array_slice($hits, 0, 50, true) as $id => $_) {
            $h = $raw[$id];
            if ($h < 2) continue;
            [$s, $m] = $this->score($q, $this->users[$id], $typed);
            if ($m >= 1 && $s > 0.35) $out[] = [$s, $this->users[$id]];
        }
        usort($out, fn ($a, $b) => $b[0] <=> $a[0] ?: $a[1]['id'] <=> $b[1]['id']);
        return array_slice($out, 0, $k);
    }

    private static function live(array $u): bool
    {
        return $u['orders'] > 0 || $u['address'];
    }

    /**
     * Decide for a written name: ['status' => matched|likely|ambiguous|none, 'user_id', 'why', 'candidates' => ids, 'score'].
     * matched = assign; likely = one clear suggestion for a person to confirm; ambiguous / none = ask.
     */
    public function decide(string $text): array
    {
        $q = self::toks($text);
        $ranked = $this->rank($text);
        $ids = array_map(fn ($r) => $r[1]['id'], $ranked);
        $res = fn ($st, $id, $why) => ['status' => $st, 'user_id' => $id, 'why' => $why, 'candidates' => $ids, 'score' => $ranked ? round($ranked[0][0], 3) : 0];
        if (! $ranked) return $res('none', null, 'none');
        [$s1, $u1] = $ranked[0];
        // an empty account never wins over a real one that could also be the person
        if (! self::live($u1)) {
            $live = array_values(array_filter(array_slice($ranked, 1), fn ($r) => self::live($r[1]) && $s1 - $r[0] <= self::W));
            if (count($live) === 1 && $live[0][0] >= self::T - self::W / 2 && count($q) >= 2) return $res('matched', $live[0][1]['id'], 'live_account');
            if ($live) return $res('ambiguous', null, 'ambiguous');
        }
        $close = array_values(array_filter($ranked, fn ($r) => $s1 - $r[0] <= self::M));
        if (count($q) >= 2 && $s1 >= self::T) {
            if (count($close) === 1) return $res('matched', $u1['id'], 'name');
            $phones = array_unique(array_map(fn ($r) => $r[1]['phone10'], $close));
            if (count($phones) === 1 && strlen((string) reset($phones)) === 10) { // one person, several accounts → the main one
                usort($close, fn ($a, $b) => $b[1]['orders'] <=> $a[1]['orders'] ?: $b[1]['id'] <=> $a[1]['id']);
                return $res('matched', $close[0][1]['id'], 'same_person');
            }
            $liveClose = array_values(array_filter($close, fn ($r) => self::live($r[1])));
            if (count($liveClose) === 1) return $res('matched', $liveClose[0][1]['id'], 'live_account');
            return $res('ambiguous', null, 'ambiguous');
        }
        // not sure enough to assign: one clear suggestion for a person, or a question
        if (count($close) === 1 && $s1 >= 0.70) return $res('likely', $u1['id'], 'suggested');
        return $res(count($close) >= 2 ? 'ambiguous' : 'none', null, count($close) >= 2 ? 'ambiguous' : 'none');
    }
}
