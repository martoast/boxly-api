<?php

namespace Tests\Unit;

use App\Services\BoxMatch;
use PHPUnit\Framework\TestCase;

/** Which box is which after an order's boxes were rewritten: a photo never ends up on a box that may be another one. */
class BoxMatchTest extends TestCase
{
    /** "Large 66x40x38 20" (name, sides, kg); $row: its order_boxes id and that row's quantity */
    private function boxes(array $list, int $order = 1, bool $rows = false, bool $numbers = true): array
    {
        $out = [];
        foreach ($list as $i => $text) {
            [$text, $row] = array_pad(explode('#', $text), 2, null); // "Large 66x40x38 20#7:1/2": unit 1 of row 7, quantity 2
            preg_match('/^(.*?)(?: ([\d.]+x[\d.]+x[\d.]+))?(?: ([\d.]+))?$/', trim($text), $m);
            $b = BoxMatch::fromLabel(trim($m[1] . ' ' . ($m[2] ?? '')));
            [$unit, $quantity] = $row ? explode('/', $row) : [null, 1];
            $n = $i + 1;
            $out[$n] = ['number' => $numbers ? $n : null, 'key' => "{$order}:{$n}", 'unit' => $unit, 'row_quantity' => (int) $quantity, 'weight' => isset($m[3]) ? (float) $m[3] : null] + $b;
        }

        return $out;
    }

    private function follow(array $before, array $after): array
    {
        $map = [];
        foreach (BoxMatch::follow($this->boxes($before), $this->boxes($after)) as $key => $number) $map[(int) explode(':', $key)[1]] = $number;
        ksort($map);

        return $map;
    }

    public function test_one_box_before_and_after_is_the_same_box_whatever_changed(): void
    {
        $this->assertSame([1 => 1], $this->follow(['Large 66x40x38 20'], ['Small 42x27x32 6']));
    }

    public function test_the_same_boxes_billed_again_keep_their_numbers(): void
    {
        $this->assertSame([1 => 1, 2 => 2], $this->follow(['Large 66x40x38 20', 'Small 42x27x32 6'], ['Large 66x40x38 20', 'Small 42x27x32 6']));
        $this->assertSame([1 => 1, 2 => 2], $this->follow(['Large 66x40x38', 'Large 66x40x38'], ['Large 66x40x38', 'Large 66x40x38']));
    }

    public function test_a_box_under_another_number_is_followed(): void
    {
        $this->assertSame([1 => 2, 2 => 1], $this->follow(['Large 66x40x38 20', 'Small 42x27x32 6'], ['Small 42x27x32 6', 'Large 66x40x38 20']));
        // the first one was taken away; two of one size told apart by their weight
        $this->assertSame([2 => 1], $this->follow(['Large 66x40x38 20', 'Large 66x40x38 9'], ['Large 66x40x38 9']) + []);
    }

    public function test_equal_boxes_are_never_guessed(): void
    {
        $this->assertSame([], $this->follow(['Large 66x40x38 20', 'Large 66x40x38 20'], ['Large 66x40x38 20']), 'one of two equal boxes is gone: which one?');
        $this->assertSame([], $this->follow(['Small 42x27x32', 'Large 66x40x38', 'Large 66x40x38'], ['Large 66x40x38', 'Large 66x40x38']), 'box 2 is still a Large, but it may be the other one');
        $this->assertSame([], $this->follow(['Large 66x40x38 20', 'Large 66x40x38 21'], ['Large 66x40x38 20.5']));
    }

    public function test_a_box_changed_for_another_is_not_the_same_box(): void
    {
        $this->assertSame([1 => 1], $this->follow(['Large 66x40x38 20', 'Small 42x27x32 6'], ['Large 66x40x38 20', 'Medium 50x40x30 12']));
        $this->assertSame([1 => 1], $this->follow(['Large 66x40x38 20', 'Large 66x40x38 9'], ['Large 66x40x38 20', 'Large 50x40x20 9']));
    }

    public function test_a_small_correction_is_the_same_box(): void
    {
        $this->assertSame([1 => 1, 2 => 2], $this->follow(['Large 66x40x38 20', 'Small 42x27x32 6'], ['Large 65x41x38 21.5', 'Small 27x42x32 6.4']));
        $this->assertSame([1 => 1, 2 => 2], $this->follow(['Large', 'Small'], ['Large 66x40x38 20', 'Small 42x27x32 6']), 'measured after the first bill');
        $this->assertSame([1 => 1, 2 => 2], $this->follow(['Medium 50x40x30 12', 'Small 42x27x32 6'], ['Reduced Medium 50x40x30 12', 'Small 42x27x32 6']), 'sold under another name');
    }

    public function test_a_box_more_leaves_the_others_where_they_were(): void
    {
        $this->assertSame([1 => 1], $this->follow(['Large 66x40x38'], ['Large 66x40x38', 'Large 66x40x38']));
        $this->assertSame([1 => 2], $this->follow(['Large 66x40x38'], ['Small 42x27x32', 'Large 66x40x38']));
        $this->assertSame([], $this->follow(['Large 66x40x38'], ['Small 42x27x32', 'Large 66x40x38', 'Large 66x40x38']));
    }

    public function test_a_kept_row_says_which_of_two_equal_boxes_it_is(): void
    {
        $this->assertSame([2 => 1], $this->follow(['Large 66x40x38#5:1/1', 'Large 66x40x38#6:1/1'], ['Large 66x40x38#6:1/1']));
        $this->assertSame([1 => 1, 2 => 2], $this->follow(['Large 66x40x38 20#5:1/1', 'Small 42x27x32 6#6:1/1'], ['Large 60x30x30 11#5:1/1', 'Small 42x27x32 6#6:1/1']), 'measured again, its row edited in place');
        $this->assertSame([], $this->follow(['Large 66x40x38#5:1/2', 'Large 66x40x38#5:2/2'], ['Large 66x40x38#5:1/1']), 'quantity 2 to 1: nobody said which one');
        $this->assertSame([2 => 2], $this->follow(['Large 66x40x38 20#5:1/1', 'Small 42x27x32 6#6:1/1'], ['Medium 50x40x30 12#5:1/1', 'Small 42x27x32 6#6:1/1']), 'the row became another size of box');
    }

    public function test_a_box_carried_from_a_merged_order_follows_only_when_it_is_the_only_one_it_can_be(): void
    {
        $carried = $this->boxes(['Small 42x27x32 6'], 9, numbers: false);
        $this->assertSame(['9:1' => 2], BoxMatch::follow([...$carried, ...$this->boxes(['Medium 50x40x30'], 8, numbers: false)], $this->boxes(['Large 66x40x38 20', 'Small 42x27x32 6'])));
        $this->assertSame([], BoxMatch::follow([...$carried, ...$this->boxes(['Small 42x27x32 6'], 8, numbers: false)], $this->boxes(['Small 42x27x32 6', 'Small 42x27x32 6'])));
    }
}
