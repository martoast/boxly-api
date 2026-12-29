<?php

namespace App\Services;

use App\Models\OrderBox;

/**
 * WHICH BOX IS WHICH after an order's boxes were rewritten (2026-12-29). Pure logic, no database.
 *
 * The rows of order_boxes are deleted and recreated on a re-bill, so a box is recognised by what it is: its name, sides and weight, its
 * number, and its row when the row was kept. The rule: a photo NEVER ends up on a box that may be another one. When it cannot be told, the
 * old box maps to nothing and a person decides.
 *
 * A box here: ['number' => 1..N or null (it came from another order), 'key' => '<order id>:<number>', 'unit' => '<row id>:<n>' or null,
 *              'row_quantity', 'name' => 'Large', 'label' => 'Large 66x40x38', 'sides' => [l, w, h] or null, 'weight' => kg or null]
 */
class BoxMatch
{
    /** A correction, not another box: up to 3 cm or 8% on a side, 2 kg or 10% on the weight. */
    private const SIDE = [3.0, 0.08];
    private const WEIGHT = [2.0, 0.10];

    /** The order's boxes from its rows: a row with quantity 3 is three boxes; numbers follow the rows' ids. [number => box] */
    public static function boxes(iterable $rows, int $orderId): array
    {
        $boxes = [];
        foreach (collect($rows)->sortBy('id') as $row) {
            $quantity = max(1, (int) $row->quantity);
            for ($n = 1; $n <= $quantity; $n++) {
                $number = count($boxes) + 1;
                $boxes[$number] = ['number' => $number, 'key' => "{$orderId}:{$number}", 'unit' => "{$row->id}:{$n}", 'row_quantity' => $quantity] + self::describe($row);
            }
        }

        return $boxes;
    }

    /** The order's units in one word: the same word, the same rows. */
    private static function units(array $boxes): string
    {
        return substr(sha1(implode(',', array_column($boxes, 'unit'))), 0, 10);
    }

    /**
     * What the API gives with each box and a photo that waits on a phone brings back (box_ref): which boxes the order had when it was taken.
     * "number-boxes in the order-how many look like this one-weight-units". [number => ref]
     */
    public static function refs(array $boxes): array
    {
        return array_map(fn ($b) => implode('-', [$b['number'], count($boxes), count(array_filter($boxes, fn ($x) => self::close($b, $x))), $b['weight'] ?? '', self::units($boxes)]), $boxes);
    }

    /**
     * The box a photo is of when it arrives after it was taken: the number may be another box by now.
     *
     * @param array $boxes [number => box] now
     * @param bool $changed only without a ref: the boxes were rewritten after the photo was taken
     * @return ?int its number now; null: a person has to say
     */
    public static function late(array $boxes, int $number, string $label, ?string $ref, bool $changed): ?int
    {
        $seen = self::fromLabel($label);
        $here = $boxes[$number] ?? null;
        $twins = 1;
        if ($ref = preg_match('/^(\d+)-(\d+)-(\d+)-([\d.]*)-(\w+)$/', (string) $ref, $m) && (int) $m[1] === $number) {
            [$total, $twins] = [(int) $m[2], (int) $m[3]];
            if ((float) $m[4] > 0) $seen['weight'] = (float) $m[4];
            if ($here && $m[5] === self::units($boxes) && (self::sameName($seen, $here) || self::close($seen, $here))) return $number; // nothing was rewritten
            if ($total === 1 && count($boxes) === 1) return array_key_first($boxes); // one box before, one after
        }
        $like = array_keys(array_filter($boxes, fn ($b) => self::close($seen, $b)));
        if (count($like) === 1 && $twins === 1) return $like[0];

        return ! $ref && ! $changed && in_array($number, $like, true) ? $number : null; // several fit: only when nothing says they moved
    }

    private static function describe(OrderBox $row): array
    {
        $name = trim(preg_replace('/\s+box$/i', '', trim((string) ($row->box_name ?: $row->box_size)))) ?: 'Caja';
        $sides = array_map(fn ($v) => (float) $v, [$row->length, $row->width, $row->height]);
        $sides = min($sides) > 0 ? $sides : null;

        return ['name' => $name, 'label' => $name . ($sides ? ' ' . implode('x', $sides) : ''), 'sides' => $sides, 'weight' => (float) $row->weight > 0 ? (float) $row->weight : null];
    }

    /** A label back into a box, as far as it says ("Large 66x40x38"). */
    public static function fromLabel(string $label): array
    {
        $sides = preg_match('/^(.*?)\s*([\d.]+)x([\d.]+)x([\d.]+)$/', trim($label), $m) ? [(float) $m[2], (float) $m[3], (float) $m[4]] : null;

        return ['name' => trim($sides ? $m[1] : $label), 'label' => trim($label), 'sides' => $sides, 'weight' => null];
    }

    /** The same box, give or take a correction. What one of them does not say (not measured yet) does not count against it. */
    public static function close(array $a, array $b): bool
    {
        $near = fn (float $x, float $y, array $by) => abs($x - $y) <= max($by[0], $by[1] * max($x, $y));
        $sides = true;
        if ($a['sides'] && $b['sides']) {
            [$x, $y] = [$a['sides'], $b['sides']];
            sort($x); // written in another order: the same box
            sort($y);
            $sides = $near($x[0], $y[0], self::SIDE) && $near($x[1], $y[1], self::SIDE) && $near($x[2], $y[2], self::SIDE);
        }
        $weight = ! $a['weight'] || ! $b['weight'] || $near($a['weight'], $b['weight'], self::WEIGHT);
        if (self::sameName($a, $b)) {
            return $sides && $weight;
        }

        // sold under another name (Medium → Reduced Medium): only with exactly its measures and its weight
        return $weight && $a['sides'] && $a['sides'] == $b['sides'] && $a['weight'] && $b['weight'];
    }

    private static function sameName(array $a, array $b): bool
    {
        return mb_strtolower($a['name']) === mb_strtolower($b['name']);
    }

    private static function signature(array $b): string
    {
        return mb_strtolower($b['name']) . '|' . json_encode([$b['sides'], $b['weight']]);
    }

    /**
     * @param array $before the boxes before (own and carried from merged orders), any keys
     * @param array $after  [number => box] now
     * @return array [key of the old box => its number now]; a box that is gone, or cannot be told from another, is not in it
     */
    public static function follow(array $before, array $after): array
    {
        $before = array_column($before, null, 'key');
        // one box before, one after: its photos stay on it, whatever changed. Not a box carried from another order: that one must look like it
        if (count($before) === 1 && count($after) === 1 && reset($before)['number'] !== null) {
            return [array_key_first($before) => array_key_first($after)];
        }
        $map = [];
        $unsure = [];
        $fewer = count($after) < count($before); // a box was taken away: "the same number" proves nothing among equal boxes
        $free = function () use (&$map, $after) { return array_diff_key($after, array_flip($map)); };
        $left = function () use (&$map, &$unsure, $before) { return array_diff_key($before, $map, $unsure); };
        $kept = fn ($o, $n) => $o['unit'] !== null && $o['unit'] === $n['unit'] && $n['row_quantity'] >= $o['row_quantity'];

        // 1. exactly the same box, its row kept
        foreach ($before as $key => $o) {
            foreach ($free() as $number => $n) {
                if ($kept($o, $n) && self::signature($o) === self::signature($n)) {
                    $map[$key] = $number;
                    break;
                }
            }
        }

        // 2. exactly the same box, its row recreated. Equal boxes are told apart by their numbers, or not at all
        $olds = $news = [];
        foreach ($left() as $key => $o) $olds[self::signature($o)][$key] = $o['number'];
        foreach ($free() as $number => $n) $news[self::signature($n)][] = $number;
        foreach ($olds as $signature => $old) {
            if (! $new = $news[$signature] ?? null) {
                continue;
            }
            $same = array_filter($old, fn ($number) => in_array($number, $new, true));
            if (count($old) === 1 && count($new) === 1) {
                $map[array_key_first($old)] = $new[0];
            } elseif (count($old) === count($new) && count($same) !== count($old)) {
                $unsure += $old; // equal boxes whose numbers moved
            } elseif (count($old) > count($new) && $fewer) {
                $unsure += $old; // one of them is gone: which one?
            } else {
                $map += $same;
                if (count($old) <= count($new)) $unsure += array_diff_key($old, $same);
            }
        }

        // 3. the row edited in place under the same name: measured, weighed, corrected
        foreach ($left() as $key => $o) {
            foreach ($free() as $number => $n) {
                if ($kept($o, $n) && self::sameName($o, $n)) {
                    $map[$key] = $number;
                    break;
                }
            }
        }

        // 4. a small correction on a recreated row: the same number, or the only one it can be
        if (! $fewer) {
            foreach ($left() as $key => $o) {
                $n = $free()[$o['number']] ?? null;
                if ($n && self::close($o, $n)) $map[$key] = $o['number'];
            }
        }
        $only = [];
        foreach ($left() as $key => $o) {
            $can = array_keys(array_filter($free(), fn ($n) => self::close($o, $n)));
            foreach ($can as $number) $only[$number][] = [$key, count($can)];
        }
        foreach ($only as $number => $who) {
            if (count($who) === 1 && $who[0][1] === 1) $map[$who[0][0]] = $number;
        }

        return $map;
    }
}
