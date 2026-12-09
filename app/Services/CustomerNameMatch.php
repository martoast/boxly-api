<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * WHO A WRITTEN NAME IS (2026-12-08). One rule for box prep's wrong-customer guard (POST /admin/box-prep/bill, expect) and for
 * POST /admin/customers/match, so the two can never disagree.
 */
class CustomerNameMatch
{
    /**
     * What Erick wrote matches the customer — the guard stops a different PERSON, never a misspelling (Henry 2026-12-08, Erick's real
     * week: "Areli Peñalazo" = Arely Peñaloza, "Paulette Mataflores" = Polet Mata Flores, "Llesenia Belasquez" = Yesenia Velázquez,
     * "María Sánchez López" = Maria Lopez whose email holds "sanchezlopez"):
     *  - the same phone (last 10 digits) or email matches at once;
     *  - by name: the FIRST written word must be the customer's first name (Alma never passes for Paulette/Polet), and every written
     *    word must be a customer name word, two or three of them run together ("mataflores", "delacruz"), or part of the email's local part — compared
     *    after Spanish sound folding (ll/y, v/b, silent h, z/s/c, qu/k, x/j, au/o, doubled letters) and allowing a near-typo
     *    (up to 25% typos on words of 4+ letters, a swap counting once, same first letter); one extra last word (an unsaved
     *    second surname) only when the whole saved name was written.
     */
    public static function expectMatches(User $customer, array $expect): bool
    {
        $digits = fn ($p) => substr(preg_replace('/\D+/', '', (string) $p), -10);
        if (! empty($expect['phone']) && strlen($digits($expect['phone'])) === 10 && $digits($expect['phone']) === $digits($customer->phone)) return true;
        if (! empty($expect['email']) && strcasecmp(trim($expect['email']), trim((string) $customer->email)) === 0) return true;
        if (empty($expect['name'])) return false;
        $words = fn ($s) => preg_split('/[^a-z0-9]+/', strtolower(\Illuminate\Support\Str::ascii((string) $s)), -1, PREG_SPLIT_NO_EMPTY);
        $want = array_values(array_filter($words($expect['name']), fn ($w) => strlen($w) > 2 && ! in_array($w, ['boxly', 'del', 'las', 'los'], true)));
        $have = $words($customer->name);
        if (! $want || ! $have) return false;
        $email = preg_replace('/[^a-z]+/', '', strtolower(\Illuminate\Support\Str::ascii(strstr((string) $customer->email, '@', true) ?: '')));
        $pairs = [];
        for ($i = 0; $i + 1 < count($have); $i++) $pairs[] = $have[$i] . $have[$i + 1];
        for ($i = 0; $i + 2 < count($have); $i++) $pairs[] = $have[$i] . $have[$i + 1] . $have[$i + 2]; // "Delacruz" = de la Cruz
        // …and never the other gender's name: María / Mario, Daniela / Danielo differ only by the last vowel a/o — two people
        $fa = self::fold($want[0]); $fb = self::fold($have[0]);
        if (strlen($fa) === strlen($fb) && substr($fa, 0, -1) === substr($fb, 0, -1) && $fa !== $fb && in_array(substr($fa, -1) . substr($fb, -1), ['ao', 'oa'], true)) return false;
        $first = self::wordMatches($want[0], [$have[0]], '');
        if (! $first) return false;
        $missed = [];
        foreach ($want as $i => $w) {
            if (! self::wordMatches($w, array_merge($have, $pairs), $email)) $missed[] = $i;
        }
        if (! $missed) return true;
        // one extra LAST word (a second surname the profile never saved: "María del Rocío Campos" = Maria del Rocío), only when every
        // name word of the customer was written — the written name holds the whole saved name and a bit more
        $named = array_values(array_filter($have, fn ($h) => strlen($h) > 2 && ! in_array($h, ['del', 'las', 'los'], true)));
        $covered = array_filter($named, fn ($h) => array_filter($want, fn ($w) => self::wordMatches($w, [$h], '')));
        return $missed === [count($want) - 1] && count($want) >= 3 && count($covered) === count($named);
    }

    /** A label's own prefix off the name: BOXLY (and its misreads Boky / Body / B0xly), FGM / FMG. */
    public static function stripLabelPrefix(?string $name): string
    {
        return trim(preg_replace('/^\W*(b[o0]x[l1i]y|b[o0]ky|b[o0]dy|fgm|fmg)\b/i', '', (string) $name));
    }

    /**
     * Could this be the customer, by name alone, without the first-name rule? Every written word (3+ letters) is one of their
     * name words or two of them run together; at least two words. For LABELS a second such customer means "ask", never a pick
     * (2026-12-08 benchmark: "Fernando Garcia" passes the strict rule for Fernando Antonio Guevara Garcia only, but José Fernando
     * García Menéndez is the likelier person).
     */
    public static function looseMatches(User $customer, string $name): bool
    {
        $words = fn ($s) => preg_split('/[^a-z0-9]+/', strtolower(Str::ascii((string) $s)), -1, PREG_SPLIT_NO_EMPTY);
        $want = array_values(array_filter($words(self::stripLabelPrefix($name)), fn ($w) => strlen($w) > 2 && ! in_array($w, ['boxly', 'del', 'las', 'los'], true)));
        $have = $words($customer->name);
        if (count($want) < 2 || ! $have) return false;
        $pairs = [];
        for ($i = 0; $i + 1 < count($have); $i++) $pairs[] = $have[$i] . $have[$i + 1];
        foreach ($want as $w) {
            if (! self::wordMatches($w, array_merge($have, $pairs), '')) return false;
        }
        return true;
    }

    /**
     * ONE PASS of the phone's reader → its customer (Neon's B2 rule, 0 wrong on the 185 gold labels). name_lines carry a source:
     *  - a 2D-barcode name (barcode_2d / 2d) is the only one used;
     *  - the ANCHOR tier (to_anchor / ocr_anchor / prefix_line: the lines by the warehouse address or with BOXLY/FGM), in order: the
     *    first line that names someone (sure, likely or ambiguous) decides;
     *  - the WHOLE-LABEL tier (full_label / ocr_line / ocr_join): sure only when every sure line agrees on ONE customer (2+ =
     *    ambiguous); else the first ambiguous line; else likely only when exactly one customer is likely.
     * Without lines, the best line (`name`) alone. Returns [the line used, labelMatch() result].
     */
    public static function pickName(array $out, $customers = null, ?array $aliases = null): array
    {
        $customers ??= self::customers(); // loaded once for every line
        $lines = array_values(array_filter(is_array($out['name_lines'] ?? null) ? $out['name_lines'] : [], fn ($l) => is_array($l) && is_string($l['text'] ?? null) && trim($l['text']) !== ''));
        $best = is_string($out['name'] ?? null) ? trim($out['name']) : '';
        if (! $lines) return [$best ?: null, self::labelMatch($best, $customers, $aliases)];
        $src = fn ($l) => strtolower((string) ($l['source'] ?? ''));
        $twoD = collect($lines)->first(fn ($l) => in_array($src($l), ['barcode_2d', '2d'], true));
        if ($twoD) {
            $m = self::labelMatch($twoD['text'], $customers, $aliases);
            return [trim($twoD['text']), $m['status'] === 'matched' && $m['why'] === 'strict' ? ['why' => '2d'] + $m : $m];
        }
        foreach ($lines as $l) {
            if (! in_array($src($l), ['to_anchor', 'ocr_anchor', 'prefix_line'], true)) continue;
            $m = self::labelMatch($l['text'], $customers, $aliases);
            if ($m['status'] !== 'none') return [trim($l['text']), $m];
        }
        $sure = []; $ambiguous = null; $likely = [];
        foreach ($lines as $l) {
            if (in_array($src($l), ['to_anchor', 'ocr_anchor', 'prefix_line', 'barcode_2d', '2d'], true)) continue;
            $m = self::labelMatch($l['text'], $customers, $aliases);
            if ($m['status'] === 'matched') $sure[$m['user_id']] ??= [trim($l['text']), $m];
            elseif ($m['status'] === 'ambiguous') $ambiguous ??= [trim($l['text']), $m];
            elseif ($m['status'] === 'likely') $likely[$m['user_id']] ??= [trim($l['text']), $m];
        }
        if (count($sure) === 1) return reset($sure);
        if (count($sure) >= 2) return [$best ?: null, self::result('ambiguous', null, 'ambiguous', array_keys($sure))];
        if ($ambiguous) return $ambiguous;
        if (count($likely) === 1) return reset($likely);
        if (count($likely) >= 2) return [$best ?: null, self::result('ambiguous', null, 'ambiguous', array_keys($likely))];
        return [$best ?: null, self::result('none', null, 'none')];
    }

    /**
     * Every rotation the phone read ([{name, name_lines}], in its order): the first pass that names someone (sure, likely or
     * ambiguous) decides; none of them → none (B2: rotate until matched — the 0° pass can look like a name and still name
     * nobody, 6 of 185 gold labels). Returns pickName()'s [line, match].
     */
    public static function pickFromPasses(array $passes, $customers = null, ?array $aliases = null): array
    {
        $customers ??= self::customers();
        if ($aliases === null) { // every remembered name the passes could hit, in ONE query (was one per line)
            $texts = [];
            foreach (array_slice($passes, 0, 4) as $p) {
                if (! is_array($p)) continue;
                if (is_string($p['name'] ?? null)) $texts[] = $p['name'];
                foreach ((array) ($p['name_lines'] ?? []) as $l) if (is_array($l) && is_string($l['text'] ?? null)) $texts[] = $l['text'];
            }
            $aliases = self::aliasRows(array_map([self::class, 'aliasKey'], $texts));
        }
        $first = null;
        foreach (array_slice($passes, 0, 4) as $p) {
            $r = self::pickName(is_array($p) ? $p : [], $customers, $aliases);
            $first ??= $r;
            if ($r[1]['status'] !== 'none') return $r;
        }
        return $first ?? [null, self::result('none', null, 'none')];
    }

    /** Remembered names for these keys: key → [['user_id' => …, 'count' => …], …]. */
    public static function aliasRows(array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys)));
        if (! $keys) return [];
        $out = [];
        foreach (\App\Models\LabelNameAlias::whereIn('name_key', $keys)->get(['name_key', 'user_id', 'count']) as $r) {
            $out[$r->name_key][] = ['user_id' => (int) $r->user_id, 'count' => (int) $r->count];
        }
        return $out;
    }

    /**
     * SPEED (2026-12-08: 1–8 s per scan on the server, Alex: "the thing holding it back the most"). Every rule needs each written word
     * to start with the same letter as a customer's word after folding (wordMatches skips any other), so only customers having a word
     * that starts with the first written word's letter AND with the second's can match — an index of folded first letters cuts
     * ~1,800 customers to a handful. Built once per customer list.
     */
    private static array $index = [];
    private static array $byId = [];
    private static function pool($customers, array $words)
    {
        $oid = spl_object_id($customers);
        if (! isset(self::$index[$oid])) {
            self::$index = []; // one list per request: never grows
            self::$byId = [$oid => $customers->keyBy('id')->all()];
            $by = [];
            foreach ($customers as $u) {
                foreach (preg_split('/[^a-z0-9]+/', strtolower(Str::ascii((string) $u->name)), -1, PREG_SPLIT_NO_EMPTY) as $h) {
                    $c = substr(self::fold($h), 0, 1);
                    if ($c !== '' && $c !== false) $by[$c][$u->id] = true;
                }
            }
            self::$index[$oid] = $by;
        }
        $by = self::$index[$oid];
        $ids = null;
        foreach ($words as $w) {
            $c = substr(self::fold($w), 0, 1);
            $set = ($c === '' || $c === false) ? [] : ($by[$c] ?? []);
            $ids = $ids === null ? $set : array_intersect_key($ids, $set);
        }
        return collect(array_intersect_key(self::$byId[$oid], $ids ?? []))->values(); // those customers, without scanning the list
    }

    /**
     * FIND A CUSTOMER BY WHAT A PERSON TYPED (2026-12-08, Alex: the user search should be faster and better). Ranked customer ids:
     *  - an email (has "@"): the email contains it;
     *  - a phone (only digits, spaces, + ( ) -; 3+ digits): the number ENDS with it first ("1940" = the phone ending 1940), then contains;
     *  - a name: every typed word, in any order, is a name word, its start ("fab"), or a near-typo / sound-alike of one (same folding
     *    as the label matcher: "fabyola" = Fabiola, "peres" = Perez) — accents and BOXLY ignored. Exact words rank above starts above typos.
     * `$customers`: users with id, name, phone, email.
     */
    public static function search(string $q, $customers, int $limit = 20): array
    {
        $q = trim($q);
        if ($q === '') return [];
        $scores = [];
        if (str_contains($q, '@')) {
            foreach ($customers as $u) if (str_contains(strtolower((string) $u->email), strtolower($q))) $scores[$u->id] = 10;
        } elseif (preg_match('/^[\d\s()+.-]+$/', $q) && strlen($d = preg_replace('/\D+/', '', $q)) >= 3) {
            foreach ($customers as $u) {
                $p = preg_replace('/\D+/', '', (string) $u->phone);
                if ($p !== '' && str_ends_with($p, $d)) $scores[$u->id] = 10;
                elseif ($p !== '' && str_contains($p, $d)) $scores[$u->id] = 5;
            }
        } else {
            $words = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower(Str::ascii(self::stripLabelPrefix($q))), -1, PREG_SPLIT_NO_EMPTY), fn ($w) => $w !== 'boxly'));
            if (! $words) return [];
            foreach ($customers as $u) {
                $have = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii((string) $u->name)), -1, PREG_SPLIT_NO_EMPTY);
                if (! $have) continue;
                for ($i = 0, $n = count($have); $i + 1 < $n; $i++) $have[] = $have[$i] . $have[$i + 1]; // "mataflores"
                $total = 0;
                foreach ($words as $w) {
                    $best = 0;
                    foreach ($have as $h) {
                        if ($h === $w) { $best = 3; break; }
                        if (str_starts_with($h, $w)) $best = max($best, 2);
                        elseif ($best < 1 && strlen($w) >= 3 && (self::fold($h) === self::fold($w) || (strlen($w) >= 4 && self::wordMatches($w, [$h], '')))) $best = 1;
                    }
                    if (! $best) { $total = 0; break; }
                    $total += $best;
                }
                if ($total) $scores[$u->id] = $total;
            }
        }
        arsort($scores);
        return array_slice(array_keys($scores), 0, $limit);
    }

    /** The key a label name is remembered by: prefix off, accents off, lower case, single spaces. */
    public static function aliasKey(?string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii(self::stripLabelPrefix($name)))));
    }

    /**
     * One label line → match, in three tiers:
     *  - SURE (status matched): exactly one customer passes the strict rule and no other passes the loose one (why strict); or a
     *    name a person already confirmed, always for that one customer, and no OTHER current customer passes strict/loose (alias).
     *    Auto-assigned.
     *  - LIKELY (status likely, user_id = that customer): only ONE customer fits at all, but not strictly (second given name,
     *    nickname, a missing surname: loose_only / partial_only) — the card shows that one customer to confirm with a tap.
     *  - UNSURE (ambiguous / none): two or more fit, or nobody — the card with candidates and search. Never a pre-pick: with two
     *    Fernando Garcias the strict rule's favourite was the WRONG one (2026-12-08 benchmark).
     * Aliases: name_key → [['user_id', 'count'], …] (aliasRows()); null = read them.
     */
    public static function labelMatch(?string $name, $customers = null, ?array $aliases = null): array
    {
        $name = self::stripLabelPrefix($name);
        if ($name === '') return self::result('none', null, 'none');
        $customers ??= self::customers();
        // only customers who could possibly match (see pool()): the first written word, and the second (both must match in every rule
        // but box prep's "one unsaved last surname", which needs 3+ words — the 2nd is never that last one)
        $want = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY), fn ($w) => strlen($w) > 2 && ! in_array($w, ['boxly', 'del', 'las', 'los'], true)));
        $cands = $want ? self::pool($customers, array_slice($want, 0, 2)) : collect();
        $strict = $cands->filter(fn ($u) => self::expectMatches($u, ['name' => $name]))->pluck('id')->all();
        $loose = $cands->filter(fn ($u) => self::looseMatches($u, $name))->pluck('id')->all();
        $all = array_values(array_unique(array_merge($strict, $loose)));
        // ONE PERSON, TWO ACCOUNTS (Alex 2026-12-08: "it should just get one of the two"): every candidate shares one phone → their
        // main account (most orders). Different phones = different people (two Fernando Garcias, two Erick Gómez) → still asked.
        if (count($all) >= 2 && ($main = self::samePerson($all, $customers))) {
            return $strict ? self::result('matched', $main, 'same_person', $all) : self::result('likely', $main, 'same_person', $all);
        }
        $key = self::aliasKey($name);
        $rows = $aliases !== null ? ($aliases[$key] ?? []) : (self::aliasRows([$key])[$key] ?? []);
        $alias = array_values(array_unique(array_column($rows, 'user_id')));
        if (count($alias) >= 2 && ($main = self::samePerson($alias, $customers))) $alias = [$main]; // remembered for both accounts of one person
        // a remembered name: one customer only, at least two words, and nobody else could also be it now — or, when another customer
        // could (two Fernando Garcias), people confirmed it for this one at least 3 times and never for anyone else (Alex 2026-12-08:
        // the Fernando Garcia who gets the packages should not need a tap every time)
        $confirmed = count($alias) === 1 ? (int) array_sum(array_column($rows, 'count')) : 0;
        if (count($alias) === 1 && str_word_count($key) >= 2 && (! array_diff($all, $alias) || $confirmed >= 3)) return self::result('matched', $alias[0], 'alias', $alias);
        if (count($strict) === 1 && count($all) === 1) return self::result('matched', $strict[0], 'strict', $all);
        if (count($all) >= 2 || count($alias) >= 2) return self::result('ambiguous', null, 'ambiguous', array_values(array_unique(array_merge($all, $alias))));
        if (count($all) === 1) return self::result('likely', $all[0], 'loose_only', $all);
        // weaker: the first name and one more written word — shown to confirm only when it is the ONLY such customer
        $w = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY), fn ($x) => strlen($x) > 2));
        if (count($w) >= 2) {
            $partial = self::pool($customers, [$w[0]])->filter(function ($u) use ($w) {
                $h = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii((string) $u->name)), -1, PREG_SPLIT_NO_EMPTY);
                return $h && self::wordMatches($w[0], [$h[0]], '') && count(array_filter(array_slice($w, 1), fn ($x) => self::wordMatches($x, $h, ''))) >= 1;
            })->pluck('id')->all();
            if (count($partial) === 1) return self::result('likely', $partial[0], 'partial_only', $partial);
            if (count($partial) >= 2 && ($main = self::samePerson($partial, $customers))) return self::result('likely', $main, 'same_person', $partial);
            if (count($partial) >= 2) return self::result('ambiguous', null, 'ambiguous', $partial);
        }
        return self::result('none', null, 'none');
    }

    /** The customer list every label match uses: id, name, phone and how many orders (to pick one person's main account). */
    public static function customers()
    {
        return User::where('role', User::ROLE_CUSTOMER)->withCount('orders')->get(['id', 'name', 'phone']);
    }

    /**
     * These accounts are ONE person when they all share one phone number (last 10 digits): returns the main account — most orders,
     * then the newest. On the 2026-12-08 data every duplicate pair (Sandra Casas, Fernanda Melo, Christopher Ventura, Gustavo Montiel,
     * Miguel Fajardo ×3) shares a phone and every pair of different people does not. Null otherwise.
     */
    public static function samePerson(array $ids, $customers): ?int
    {
        $group = $customers->whereIn('id', $ids)->values();
        if ($group->count() < 2 || $group->count() !== count(array_unique($ids))) return null;
        $phones = $group->map(fn ($u) => substr(preg_replace('/\D+/', '', (string) $u->phone), -10))->unique()->values();
        if ($phones->count() !== 1 || strlen((string) $phones[0]) !== 10) return null;
        return (int) $group->sortBy([['orders_count', 'desc'], ['id', 'desc']])->first()->id;
    }

    private static function result(string $status, ?int $userId, string $why, array $candidates = []): array
    {
        return ['status' => $status, 'user_id' => $userId, 'why' => $why, 'candidates' => array_values(array_map('intval', $candidates))];
    }

    /** One written word against the customer's words (and the email's local part): sound-folded, a near-typo allowed. */
    public static function wordMatches(string $w, array $have, string $email): bool
    {
        $fw = self::fold($w);
        foreach ($have as $h) {
            $fh = self::fold($h);
            if ($fw === $fh) return true;
            // a typo starts with the right letter: Ernandez is Hernández, never Fernández (different surnames often differ only there)
            if ($fw === '' || $fh === '' || $fw[0] !== $fh[0]) continue;
            // compared folded and as written, so a slip inside a folded pair still counts ("Mlilan" = Millan); a swap is one typo ("Morneo")
            foreach ([[$fw, $fh], [$w, $h]] as [$a, $b]) {
                if (min(strlen($a), strlen($b)) >= 4 && self::typos($a, $b) <= floor(max(strlen($a), strlen($b)) * 0.25)) return true;
            }
        }
        // a word of 4+ letters inside the email's local part ("sanchez" in sanchezlopez@…), folded or not
        return strlen($w) >= 4 && $email !== '' && (str_contains($email, $w) || str_contains(self::fold($email), $fw));
    }

    /** Edit distance where two neighbour letters swapped count once (optimal string alignment). */
    public static function typos(string $a, string $b): int
    {
        $n = strlen($a); $m = strlen($b); $d = [];
        for ($i = 0; $i <= $n; $i++) $d[$i][0] = $i;
        for ($j = 0; $j <= $m; $j++) $d[0][$j] = $j;
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
            }
        }
        return $d[$n][$m];
    }

    /** Spanish sound-alikes made equal: ll→y, v→b, silent h, z / soft c → s, qu / hard c → k, x → j, au → o, doubled letters once. */
    public static function fold(string $w): string
    {
        $w = strtolower($w);
        $w = str_replace(['ll', 'au', 'qu', 'ce', 'ci', 'ch'], ['y', 'o', 'k', 'se', 'si', '#'], $w);
        $w = str_replace('h', '', $w);
        $w = str_replace('#', 'ch', $w);
        $w = strtr($w, ['v' => 'b', 'z' => 's', 'c' => 'k', 'x' => 'j', 'w' => 'u']);
        $w = preg_replace('/(.)\1+/', '$1', $w);
        return preg_replace('/y$/', 'i', $w);
    }


    /** MX phone in E.164: 10 digits → +52XXXXXXXXXX; 52 + 10 digits → +52…; an old mobile 521 + 10 → +52…; anything else as given. */
    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') return $phone;
        $trimmed = trim($phone);
        $d = preg_replace('/\D+/', '', $trimmed);
        if (strlen($d) === 10) return '+52' . $d;
        if (strlen($d) === 12 && str_starts_with($d, '52')) return '+' . $d;
        if (strlen($d) === 13 && str_starts_with($d, '521')) return '+52' . substr($d, 3);
        if (str_starts_with($trimmed, '+')) return '+' . $d;
        return $trimmed;
    }
}
