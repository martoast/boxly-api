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
