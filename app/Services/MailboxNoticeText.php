<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * Reads the PO box's notices: tracking numbers out of free text, and WhatsApp "Export chat" files.
 *
 * The carrier formats are the ones proven on real labels (app repo, utils/labelTracking.ts). Typed text also holds phones,
 * order numbers and prices, so a digits-only number must prove itself: its carrier's check digit, or a label right before it.
 */
class MailboxNoticeText
{
    /** Our box number at the PO box: never the last group of a number printed with spaces. */
    private const BOX = '835';

    /** One whole token that can only be a tracking number. */
    private const FORMATS = [
        'ups' => '/^1Z[0-9A-Z]{16}$/',
        'usps' => '/^9[1-5]\d{20,24}$/',
        'lasership' => '/^1LS[0-9A-Z]{9,20}$/',
        'better_trucks' => '/^BTS_[0-9A-Z]{6,}$/',
        'amazon' => '/^TBA\d{9,15}$/',
        'ontrac' => '/^[A-Z]\d{14}$/',
        'dashlink' => '/^DD(?=(?:[A-Z]*\d){2})[0-9A-Z]{15}$/',
        'gofo' => '/^GFUS\d{14}$/',
        'jt' => '/^JT\d{13,16}$/',
        'dhl' => '/^(?:JJD\d{16,20}|JD0\d{15,19})$/',
        'intl_post' => '/^[A-Z]{2}\d{9}[A-Z]{2}$/',
        'ups_mi' => '/^MI\d{18}$/',
        'swiftx' => '/^SWX\d{18}$/',
        'speedx' => '/^SPX[A-Z]{3}\d{10,14}$/',
        'uniuni' => '/^UUS(?=(?:[A-Z]*\d){8})[0-9A-Z]{10,22}$/', // public format, not seen on our own labels yet
        'veho' => '/^(?=.*[A-F])(?=.*\d)[0-9A-F]{17}$/',
    ];

    private const NUMBER_WORDS = '(?:\s*(?:numbers?|n[uú]m(?:eros?)?|nos?|nro|id|code|c[oó]digo|is|es|de|del|env[ií]o|paquetes?|ups|usps|fed\s?ex|dhl|amazon|ontrac)\b\.?)*';

    /** "Tracking number: ", "Número de rastreo: ", "*Tracking* #" ... */
    private const LABEL = '(?<![\p{L}\p{N}])(?:trackings?|track|trk|rastreos?|gu[ií]as?|seguimiento)(?![\p{L}\p{N}])'.self::NUMBER_WORDS.'[\s.:#°º()*_`=-]*';

    /** What stands right before a number that is something else. */
    private const NOT_TRACKING = '/(?:[$+]|(?<!\p{L})(?:order|orden|pedido|compra|invoice|factura|confirmation|confirmaci[oó]n|ref|reference|referencia|account|cuenta|upc|sku|item|tel|tel[eé]fono|cel|celular|m[oó]vil|phone|cell|whats\s?app|call|text|llama(?:r|me)?|marca(?:r)?)(?!\p{L})(?:\s*(?:numbers?|n[uú]m(?:ero)?|no|nro|id|code|is|es|al?|me|us|at)\b\.?)*)[\s.:#°º()*_`-]*$/iu';

    /** The form two sides are compared in: spec matching rule 1. */
    public static function key(string $tracking): string
    {
        $s = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $tracking));
        if (preg_match('/^(?:96\d{32}|1\d{33})$/', $s)) {
            return substr($s, -12);
        }
        // THE PO BOX'S OWN SCANNER (its export, 2026-12-29: 91 of 463 notices). It keeps the tail of a longer barcode: 4 digits of the ZIP
        // before a USPS number (26 digits), and "00" before a FedEx one (14). The check digit says it is one.
        if (preg_match('/^\d{4}(9[1-5]\d{20})$/', $s, $m) && ! preg_match('/^9[1-5]/', $s) && self::mod10Valid($m[1])) {
            return $m[1];
        }
        if (preg_match('/^00(\d{12})$/', $s, $m) && self::fedexValid($m[1])) {
            return $m[1];
        }

        return self::withoutZip($s);
    }

    /** @return array<int, array{tracking: string, carrier: ?string}> in reading order, each number once */
    public static function trackingNumbers(string $text): array
    {
        $text = self::plain($text);
        $found = []; // byte offset => [end, tracking, carrier]
        $blank = fn (string $s) => str_repeat(' ', strlen($s));

        // links: a number in a tracking link counts, an id in any other link does not; e-mail addresses never do
        $text = (string) preg_replace_callback('~(?:https?://|www\.)\S+~iu', function (array $m) use (&$found, $blank) {
            [$url, $at] = $m[0];
            $tracks = (bool) preg_match('/track|trk|fedex|veho/i', $url);
            preg_match_all('/BTS_[0-9A-Za-z]+|[0-9A-Za-z]+/', $url, $tokens, PREG_OFFSET_CAPTURE);
            foreach ($tokens[0] as [$token, $offset]) {
                $hit = self::classify($token) ?? (self::fedexValid($token) ? [$token, 'fedex'] : null);
                if ($hit && ($tracks || ! in_array($hit[1], ['fedex', 'veho', 'ontrac'], true))) {
                    $found[$at + $offset] = [$at + $offset + strlen($token), ...$hit];
                }
            }

            return $blank($url);
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
        $text = (string) preg_replace_callback('/\S+@\S+/u', fn (array $m) => $blank($m[0]), $text);

        preg_match_all('/BTS_[0-9A-Z]+|[\p{L}\p{N}]+/iu', $text, $tokens, PREG_OFFSET_CAPTURE);
        $tokens = $tokens[0];
        for ($i = 0; $i < count($tokens);) {
            $hit = self::at($text, $tokens, $i);
            if ($hit) {
                [$used, $tracking, $carrier] = $hit;
                $last = $tokens[$i + $used - 1];
                $found[$tokens[$i][1]] = [$last[1] + strlen($last[0]), $tracking, $carrier];
            }
            $i += $hit[0] ?? 1;
        }
        self::addLabelled($text, $found);

        ksort($found);
        $out = [];
        foreach ($found as [, $tracking, $carrier]) {
            $key = self::key($tracking);
            if ($carrier === null && $key !== $tracking && ($hit = self::classify($key) ?? (self::fedexValid($key) ? [$key, 'fedex'] : null))) {
                [$tracking, $carrier] = $hit; // the number people know, without what the PO box's scanner put before it
            }
            $out[$key] ??= ['tracking' => $tracking, 'carrier' => $carrier];
        }

        return array_values($out);
    }

    /**
     * A WhatsApp "Export chat" .txt (iOS or Android, Spanish or English). System lines and deleted messages are left out;
     * a photo without words is kept with text null.
     *
     * external_id = minute + text + its turn among equal messages of that minute. Not the sender: another phone may have saved
     * the contact under another name.
     *
     * @return array<int, array{external_id: string, received_at: Carbon, text: ?string, sender: string}>
     */
    public static function parseExport(string $txt, string $tz): array
    {
        $txt = self::utf8($txt);
        $messages = [];
        $style = null;
        $open = false; // whether a following line continues a message we keep
        foreach (preg_split('/\r\n|\r|\n/', $txt) as $raw) {
            $line = self::plain($raw);
            $head = self::header($line);
            if ($head && $head['style'] === ($style ??= $head['style'])) {
                $open = false;
                if (! preg_match('/^(.+?):(?:\s+(.*))?$/u', $head['rest'], $m) || self::isSystemSender($m[1])) {
                    $messages[] = $head + ['system' => true]; // its date still helps to tell the day from the month

                    continue;
                }
                $open = true;
                // iOS puts an invisible mark before everything WhatsApp itself wrote (calls, group changes, "image omitted")
                $generated = $style === 'ios' && preg_match('/^[^\]]*\]\s*[^:]*:\s*\x{200E}/u', $raw);
                $messages[] = $head + ['system' => false, 'generated' => $generated, 'sender' => trim(ltrim($m[1], '~ ')), 'lines' => [$m[2] ?? '']];
            } elseif ($open) {
                $messages[array_key_last($messages)]['lines'][] = $line;
            }
        }

        $monthFirst = self::monthFirst($messages, $tz);
        $turns = [];
        $out = [];
        foreach ($messages as $message) {
            $at = $message['system'] ? null : self::moment($message, $monthFirst, $tz);
            if (! $at) {
                continue;
            }
            [$text, $deleted] = self::body(implode("\n", $message['lines']));
            $system = $message['generated'] && $text !== null && ! self::hasMedia($message['lines']) && ! self::trackingNumbers($text);
            if ($deleted || $system) {
                continue;
            }
            $id = sha1($at->format('Y-m-d H:i').'|'.$text);
            $turns[$id] = ($turns[$id] ?? 0) + 1;
            $out[] = [
                'external_id' => 'wa-'.substr($id, 0, 32).'-'.$turns[$id],
                'received_at' => $at,
                'text' => $text,
                'sender' => $message['sender'],
            ];
        }

        return $out;
    }

    // ── tracking numbers ────────────────────────────────────────────────────────────────────────────────────────────────

    /** The tracking number starting at token $i: [tokens used, tracking, carrier], or null. */
    private static function at(string $text, array $tokens, int $i): ?array
    {
        [$first, $start] = $tokens[$i];
        if ($hit = self::classify($first)) {
            return [1, ...$hit];
        }

        // the groups printed after it with only a space or a dash between them
        $groups = [$first];
        $loose = ctype_digit($first) ? $first : ''; // digits only, also across the brackets of a printed FedEx Ground number
        $looseUsed = 1;
        $near = true;
        for ($j = $i + 1; $j < min(count($tokens), $i + 16); $j++) {
            $end = $tokens[$j - 1][1] + strlen($tokens[$j - 1][0]);
            $gap = substr($text, $end, $tokens[$j][1] - $end);
            $near = $near && preg_match('/^(?: {1,2}|-)$/', $gap) && ctype_alnum($tokens[$j][0]);
            if ($near) {
                $groups[] = $tokens[$j][0];
            }
            if ($loose !== '' && strlen($loose) < 34 && ctype_digit($tokens[$j][0]) && preg_match('/^[ ()]{1,3}$/', $gap)) {
                $loose .= $tokens[$j][0];
                $looseUsed++;
            } elseif (! $near) {
                break;
            }
        }
        if ($looseUsed > 1 && strlen($loose) === 34 && preg_match('/^(?:96|1)/', $loose) && self::fedexValid(substr($loose, -12))) {
            return [$looseUsed, substr($loose, -12), 'fedex'];
        }

        return ctype_digit($first)
            ? self::digitsAt($text, $tokens, $i, $groups)
            : self::prefixedAt($groups);
    }

    /** One token whose format says it all: [tracking, carrier], or null. */
    private static function classify(string $token): ?array
    {
        if (! preg_match('/^[0-9A-Za-z_]{10,40}$/', $token)) {
            return null;
        }
        $s = self::withoutZip(strtoupper($token));
        if (preg_match('/^(?:96\d{32}|1\d{33})$/', $s)) {
            return [substr($s, -12), 'fedex'];
        }
        if (preg_match('/^TF\d{5}(\d{13})$/', $s, $m)) {
            return [$m[1], 'tforce']; // the label prints only the last 13 digits
        }
        foreach (self::FORMATS as $carrier => $format) {
            if (preg_match($format, $s)) {
                return [$carrier === 'veho' ? strtolower($s) : $s, $carrier]; // Veho prints it in lower case, scans keep it so
            }
        }

        return null;
    }

    /** "1Z 999 AA1 01 2345 6784", "TBA 1234 5678 9012", "LT 123 456 785 US". */
    private static function prefixedAt(array $groups): ?array
    {
        $all = array_map('strtoupper', $groups);
        if (str_starts_with($all[0], '1Z') && strlen($all[0]) <= 6) {
            $s = '';
            foreach ($all as $k => $group) {
                $s .= $group;
                if (strlen($s) >= 18) {
                    $used = array_slice($all, 0, $k + 1);
                    $sizes = implode('-', array_map('strlen', $used));
                    $digitless = array_filter(array_slice($used, 1), fn ($g) => ! preg_match('/\d/', $g));
                    $printed = in_array($sizes, ['2-3-3-2-4-4', '5-3-2-4-4'], true);

                    return strlen($s) === 18 && ($printed || ! $digitless) ? [$k + 1, $s, 'ups'] : null;
                }
            }

            return null;
        }

        // international post: two letters, nine digits, two letters
        if (preg_match('/^[A-Z]{2}\d{0,9}$/', $groups[0])) {
            $s = '';
            foreach ($groups as $k => $group) {
                $s .= $group;
                if (strlen($s) >= 13) {
                    if ($k > 0 && self::s10Valid($s)) {
                        return [$k + 1, $s, 'intl_post'];
                    }
                    break;
                }
            }
        }

        $skip = 1;
        if ($all[0] === 'SPX' && preg_match('/^[A-Z]{3}$/', $all[1] ?? '')) {
            $all[0] .= $all[1];
            $skip = 2;
        }
        if (! preg_match('/^(TBA|GFUS|JT|JJD|JD|SPX[A-Z]{3}|MI|SWX|UUS|[CD])(\d{0,5})$/', $all[0], $m)) {
            return null;
        }
        $digits = $m[2] === '' ? [] : [$m[2]];
        $best = null;
        foreach (array_slice($all, $skip) as $k => $group) {
            if (! ctype_digit($group)) {
                break;
            }
            $digits[] = $group;
            if ($best && $group === self::BOX) {
                break;
            }
            if ((count($digits) === 1 || self::even($digits)) && $hit = self::classify($m[1].implode('', $digits))) {
                $best = [$skip + $k + 1, ...$hit];
            }
        }

        return $best;
    }

    /** Digits only, in one piece or in printed groups: USPS, FedEx 12 / 15, DHL Express 10. */
    private static function digitsAt(string $text, array $tokens, int $i, array $groups): ?array
    {
        $start = $tokens[$i][1];
        $digits = [];
        foreach ($groups as $group) {
            if (! ctype_digit($group)) {
                break;
            }
            $digits[] = $group;
        }
        $first = $digits[0];
        $before = mb_strcut($text, max(0, $start - 80), min(80, $start));

        // USPS: 9400 1000 0000 0000 0000 00
        if (preg_match('/^9[1-5]/', $first)) {
            for ($n = count($digits); $n > 1; $n--) {
                $part = array_slice($digits, 0, $n);
                $s = implode('', $part);
                if (! preg_match(self::FORMATS['usps'], $s)) {
                    continue;
                }
                $valid = self::mod10Valid($s);
                if ((self::even($part) && ($valid || in_array(strlen($s), [22, 26], true))) || ($valid && $n === count($digits))) {
                    return [$n, $s, 'usps'];
                }
            }
        }

        if (preg_match(self::NOT_TRACKING, $before)) {
            return null;
        }
        $named = preg_match('/fed\s?ex(?:\s+(?:ground|express|home|delivery))*'.self::NUMBER_WORDS.'[\s.:#°º()*_`-]*$/iu', $before);
        $labelled = preg_match('/'.self::LABEL.'$/iu', $before);

        // FedEx, in one piece
        if (in_array(strlen($first), [12, 15], true)) {
            // 52 + ten digits is a Mexican phone unless the text says otherwise
            $phone = strlen($first) === 12 && str_starts_with($first, '52') && ! $named && ! $labelled;

            return ! $phone && ($named || self::fedexValid($first)) ? [1, $first, 'fedex'] : null;
        }

        // FedEx, printed 1234 5678 9012 or 1234 5678 9012 345
        $sizes = array_map('strlen', $digits);
        if (array_slice($sizes, 0, 3) === [4, 4, 4]) {
            $twelve = implode('', array_slice($digits, 0, 3));
            $fifteen = ($sizes[3] ?? 0) === 3 ? $twelve.$digits[3] : null;
            if ($fifteen && self::fedexValid($fifteen) && ! ($digits[3] === self::BOX && self::fedexValid($twelve))) {
                return [4, $fifteen, 'fedex'];
            }
            // part of a longer row of fours is a card or a cut number, unless the row is several FedEx numbers
            $fours = 0;
            while (($sizes[$fours] ?? 0) === 4) {
                $fours++;
            }
            $joined = $i > 0 && preg_match('/(?<!\d)\d{4}[ -]$/', $before);
            if (self::fedexValid($twelve) ? $fours % 3 === 0 && (! $joined || self::afterFedex($before)) : $named && $fours === 3) {
                return [3, $twelve, 'fedex'];
            }
        }
        if (array_slice($sizes, 0, 3) === [5, 5, 5] && self::fedexValid($s = implode('', array_slice($digits, 0, 3)))) {
            return [3, $s, 'fedex'];
        }

        // DHL Express waybill: ten digits mean nothing alone, so DHL must be named on the line and the check digit agree
        $n = $sizes[0] === 10 ? 1 : (array_slice($sizes, 0, 3) === [2, 4, 4] ? 3 : 0);
        if ($n) {
            $s = implode('', array_slice($digits, 0, $n));
            $from = (int) strrpos("\n".substr($text, 0, $start), "\n");
            $line = strtok(substr($text, $from), "\n");
            if (preg_match('/\bdhl\b/i', (string) $line) && (int) substr($s, 0, 9) % 7 === (int) $s[9]) {
                return [$n, $s, 'dhl'];
            }
        }

        return null;
    }

    /** "Tracking: ABC12345678": an unknown format is kept when the text says what it is, and so is the list that follows it. */
    private static function addLabelled(string $text, array &$found): void
    {
        preg_match_all('/'.self::LABEL.'/iu', $text, $labels, PREG_OFFSET_CAPTURE);
        $bullet = '/\G[\s*_`•-]*(?:\d{1,2}[.)]\s+)?/u';
        foreach ($labels[0] as [$label, $offset]) {
            $pos = $offset + strlen($label);
            for ($item = 0; $item < 200; $item++) {
                preg_match($bullet, $text, $m, 0, $pos);
                $pos += strlen($m[0]);
                if (isset($found[$pos])) {
                    $pos = $found[$pos][0];
                } else {
                    $value = self::labelledValue($text, $pos, $item > 0);
                    if (! $value) {
                        break;
                    }
                    $found[$pos] = [$pos + $value[0], $value[1], null];
                    $pos += $value[0];
                }
                if (! preg_match('/\G[ *_`]*(?:[,;\/&|\n]|(?:y|e|and)(?= ))\s*(?:(?:y|e|and)(?= ))?/iu', $text, $m, 0, $pos)) {
                    break;
                }
                $pos += strlen($m[0]);
            }
        }
    }

    /** [length in the text, number] of the unknown number at $pos, or null. */
    private static function labelledValue(string $text, int $pos, bool $inList): ?array
    {
        $raw = null;
        if (preg_match('/\G(?:[A-Z]{1,6}[ -]?)?(\d{3,5}(?:[ -]\d{1,5})+)(?![\p{L}\p{N}])/u', $text, $m, 0, $pos)) {
            $groups = preg_split('/[ -]/', $m[1]);
            $raw = $m[0];
            if (count($groups) > 2 && end($groups) === self::BOX) {
                array_pop($groups);
                $raw = substr($raw, 0, -strlen(self::BOX) - 1);
            }
            if (! self::even($groups) || array_map('strlen', $groups) === [3, 3, 4] || strlen(implode('', $groups)) < 8) {
                $raw = null;
            }
        }
        if ($raw === null) {
            if (! preg_match('/\G[0-9A-Za-z]+(?:[-_][0-9A-Za-z]+)*(?![\p{L}\p{N}@])/u', $text, $m, 0, $pos)) {
                return null;
            }
            $raw = $m[0];
        }
        $s = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $raw));
        $date = preg_match('/^20\d\d[01]\d[0-3]\d$/', $s) || preg_match('/^\d{1,2}-\d{1,2}-\d{2,4}$/', $raw);
        $phone = preg_match('/^\d{3}-\d{3}-\d{4}$/', $raw);
        if (strlen($s) < 8 || strlen($s) > 40 || preg_match_all('/\d/', $s) < 5 || $date || $phone) {
            return null;
        }
        if ($inList) {
            // further down a list a phone, a ZIP+4 or the start of a sentence may follow
            $whole = preg_match('/\G[ *_`]*(?:[,;\/&|\n]|$|(?:y|e|and) )/iu', $text, $m, 0, $pos + strlen($raw));
            if (! $whole || preg_match('/^(?:\d{10}|1\d{10}|521?\d{10})$/', $s) || preg_match('/^\d{5}-\d{4}$/', $raw)) {
                return null;
            }
        }

        return [strlen($raw), $s];
    }

    /** USPS barcode: 420 + ZIP (5 or 9 digits) + the number. */
    private static function withoutZip(string $s): string
    {
        $short = preg_match('/^420\d{5}(9[1-5]\d{20,24})$/', $s, $five);
        $long = preg_match('/^420\d{9}(9[1-5]\d{20,24})$/', $s, $nine);
        if ($short && $long) { // both readings fit: the check digit decides
            return self::mod10Valid($five[1]) || ! self::mod10Valid($nine[1]) ? $five[1] : $nine[1];
        }

        return $short ? $five[1] : ($long ? $nine[1] : $s);
    }

    /** Groups as printed: all the same size (3 to 5), the last one may be shorter. */
    private static function even(array $groups): bool
    {
        $size = strlen($groups[0]);
        $last = strlen(end($groups));

        return $size >= 3 && $size <= 5 && $last <= $size
            && ! array_filter(array_slice($groups, 0, -1), fn ($g) => strlen($g) !== $size);
    }

    /** The row of fours before this one is itself made of FedEx numbers. */
    private static function afterFedex(string $before): bool
    {
        return preg_match('/(?<!\d)(\d{4})[ -](\d{4})[ -](\d{4})[ -]$/', $before, $m) && self::fedexValid($m[1].$m[2].$m[3]);
    }

    private static function fedexValid(string $s): bool
    {
        if (preg_match('/^\d{15}$/', $s)) {
            return self::mod10Valid($s);
        }
        if (! preg_match('/^\d{12}$/', $s) || (int) $s === 0) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 11; $i++) {
            $sum += (int) $s[$i] * [3, 1, 7][$i % 3];
        }

        return $sum % 11 % 10 === (int) $s[11];
    }

    private static function mod10Valid(string $s): bool
    {
        $sum = 0;
        foreach (str_split(strrev($s)) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 ? 3 : 1);
        }

        return $sum % 10 === 0 && (int) trim($s, '0') !== 0;
    }

    private static function s10Valid(string $s): bool
    {
        if (! preg_match('/^[A-Z]{2}(\d{8})(\d)[A-Z]{2}$/', $s, $m)) {
            return false;
        }
        $sum = 0;
        foreach ([8, 6, 4, 2, 3, 5, 9, 7] as $i => $weight) {
            $sum += (int) $m[1][$i] * $weight;
        }
        $check = 11 - $sum % 11;

        return (int) $m[2] === ($check === 10 ? 0 : ($check === 11 ? 5 : $check));
    }

    // ── WhatsApp export ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** The date, time and rest of a line that starts a message, or null. */
    private static function header(string $line): ?array
    {
        $date = '(\d{1,4})[\/.-](\d{1,2})[\/.-](\d{1,4}),?\s+(\d{1,2})[:.](\d{2})(?:[:.](\d{2}))?\s*([ap]\.?\s?m\.?)?';
        if (preg_match('/^\['.$date.'\]\s*(.*)$/iu', $line, $m)) {
            $style = 'ios';
        } elseif (preg_match('/^'.$date.'\s+-\s+(.*)$/iu', $line, $m)) {
            $style = 'android';
        } else {
            return null;
        }
        [, $a, $b, $c, $hour, $minute, $second, $half, $rest] = $m;
        $yearFirst = strlen($a) === 4;
        $hour = (int) $hour;
        if ($half !== '') {
            $hour = $hour % 12 + (strtolower($half[0]) === 'p' ? 12 : 0);
        }
        $head = [
            'style' => $style, 'rest' => $rest, 'half' => $half, 'yearFirst' => $yearFirst,
            'a' => (int) ($yearFirst ? $b : $a), 'b' => (int) ($yearFirst ? $c : $b), 'year' => (int) ($yearFirst ? $a : $c),
            'time' => [$hour % 24, (int) $minute, (int) $second],
        ];
        $head['year'] += $head['year'] < 100 ? 2000 : 0;
        $real = checkdate($head['a'], $head['b'], $head['year']) || (! $yearFirst && checkdate($head['b'], $head['a'], $head['year']));

        return $real && $hour <= 24 && $minute < 60 && (int) $second < 60 ? $head : null;
    }

    private static function moment(array $head, bool $monthFirst, string $tz): ?Carbon
    {
        [$month, $day] = $monthFirst || $head['yearFirst'] ? [$head['a'], $head['b']] : [$head['b'], $head['a']];
        if (! checkdate($month, $day, $head['year'])) {
            return null;
        }

        return Carbon::create($head['year'], $month, $day, ...[...$head['time'], $tz])->utc();
    }

    /** 12/28 or 28/12? One answer for the whole file, from the strongest sign it gives. */
    private static function monthFirst(array $heads, string $tz): bool
    {
        $heads = array_values(array_filter($heads, fn ($h) => ! $h['yearFirst']));
        if (! $heads) {
            return true;
        }
        // 1. a number over 12 can only be the day
        $day = count(array_filter($heads, fn ($h) => $h['a'] > 12));
        $month = count(array_filter($heads, fn ($h) => $h['b'] > 12));
        if ($day !== $month) {
            return $month > $day;
        }
        // 2. a chat only moves forward, and not into the future; 3. the reading in which the messages lie closer together
        $score = function (bool $monthFirst) use ($heads, $tz) {
            $times = array_map(fn ($h) => self::moment($h, $monthFirst, $tz)?->getTimestamp() ?? 0, $heads);
            $back = 0;
            foreach ($times as $i => $time) {
                $back += $i && $time < $times[$i - 1] - 86400 ? 1 : 0;
            }

            return [$back, max($times) > Carbon::now()->getTimestamp() + 86400 ? 1 : 0, intdiv(max($times) - min($times), 86400)];
        };
        $a = $score(true);
        $b = $score(false);
        if ($a !== $b) {
            return $a < $b;
        }

        // 4. nothing in the dates: "3:26 PM" is how a US phone writes, "p. m." and 24 hours are not
        return (bool) preg_match('/^[AP]M$/', $heads[0]['half']);
    }

    /** Android writes "Ana changed the subject to "Box: news"" with no mark: the part before the colon gives it away. */
    private static function isSystemSender(string $sender): bool
    {
        return mb_strlen($sender) > 100 || preg_match(
            '/\s(?:changed|added|removed|created|joined|pinned|turned on|turned off|cambi[oó]|cambiaste|añadi[oó]|agreg[oó]|elimin[oó] a|cre[oó]|creaste|fij[oó])\s/iu', $sender.' ');
    }

    private const MEDIA = '/(?:<[^<>\n]*(?:omitted|omitid[oa]s?)>'
        .'|<(?:attached|adjunto|archivo adjunto):[^<>\n]*>'
        .'|^[^\n]*\.\w{2,5} \((?:file attached|archivo adjunto)\)'
        .'|^[^\n]*(?:document omitted|documento omitido)\s*$'
        .'|(?:^|(?<=\s))(?:image|video|video note|audio|sticker|gif|contact card|imagen|nota de video|tarjeta de contacto)\s+(?:omitted|omitid[oa])\s*$)/imu';

    private static function hasMedia(array $lines): bool
    {
        return (bool) preg_match(self::MEDIA, implode("\n", $lines));
    }

    /** [the words of a message or null, whether it was deleted]. */
    private static function body(string $text): array
    {
        $text = preg_replace('/\s*<(?:this message was edited|se edit[oó] este mensaje|este mensaje fue editado|mensaje editado|editado|edited)\.?>/iu', '', $text);
        $text = trim((string) preg_replace(self::MEDIA, '', $text));
        $deleted = preg_match('/^(?:this message was deleted|you deleted this message|se elimin[oó] este mensaje|este mensaje fue eliminado|eliminaste este mensaje|mensaje eliminado)(?: by admin[^\n]*| por [^\n]*)?\.?$/iu', $text);

        return [$text === '' || $text === 'null' ? null : $text, (bool) $deleted];
    }

    // ── text ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Without invisible marks; every kind of space is a space and every kind of dash a dash. */
    private static function plain(string $s): string
    {
        $s = self::utf8($s);
        $s = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{00AD}]/u', '', $s);
        $s = preg_replace('/[\t\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $s);

        return str_replace(["\r\n", "\r"], "\n", preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $s));
    }

    private static function utf8(string $s): string
    {
        if (str_starts_with($s, "\xFF\xFE") || str_starts_with($s, "\xFE\xFF")) {
            return mb_convert_encoding(substr($s, 2), 'UTF-8', $s[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
        }

        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
}
