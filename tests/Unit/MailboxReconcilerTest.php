<?php

namespace Tests\Unit;

use App\Services\MailboxReconciler;
use PHPUnit\Framework\TestCase;

/**
 * The PO box check's rules, with no database. All numbers are made up.
 *
 *   vendor/bin/phpunit tests/Unit/MailboxReconcilerTest.php
 */
class MailboxReconcilerTest extends TestCase
{
    private const NOW = '2027-03-31 20:00';
    private int $id = 0;

    protected function setUp(): void
    {
        $this->id = 0;
    }

    private function at(string $t): int
    {
        return strtotime("{$t} UTC");
    }

    private function ups(int $n): string
    {
        return '1ZTEST' . str_pad((string) ($n * 7919), 12, '0', STR_PAD_LEFT);
    }

    private function scan(string $at, ?string $tracking, array $extra = []): array
    {
        return $extra + ['id' => ++$this->id, 'at' => $this->at($at), 'tracking_number' => $tracking, 'other_tracking' => [], 'barcodes' => [],
            'carrier' => null, 'recipient_name' => null, 'image_url' => null, 'by' => 'Operator'];
    }

    private function notice(string $at, ?string $tracking): array
    {
        return ['id' => ++$this->id, 'at' => $this->at($at), 'tracking_number' => $tracking, 'carrier' => null, 'text' => $tracking];
    }

    private function pickup(string $at, ?int $charged = null): array
    {
        return ['id' => ++$this->id, 'at' => $this->at($at), 'charged_count' => $charged, 'charged_amount_cents' => null, 'note' => null, 'source' => 'manual'];
    }

    private function settle(array $on, string $reason, bool $scan = false): array
    {
        return ['id' => ++$this->id, 'notice_id' => $scan ? null : $on['id'], 'label_scan_id' => $scan ? $on['id'] : null, 'reason' => $reason,
            'note' => null, 'by' => 'Admin', 'at' => $this->at(self::NOW)];
    }

    /** A notice long before everything, so no chapter is "before the first notice". */
    private function run_(array $scans, array $notices, array $pickups = [], array $resolutions = [], string $now = self::NOW, ?string $first = '2026-01-01 00:00'): array
    {
        return MailboxReconciler::reconcile($scans, $notices, $pickups, $resolutions, $this->at($now), $first ? $this->at($first) : null);
    }

    private function statuses(array $chapter): array
    {
        $s = array_column($chapter['rows'], 'status');
        sort($s);

        return $s;
    }

    // ---- matching ----------------------------------------------------------------------------

    public function test_a_number_matches_in_any_field_of_the_label_and_in_any_spelling(): void
    {
        $usps = '9400100000000000000017';
        $r = $this->run_([
            $this->scan('2027-03-10 18:00', '1z test 0000 0000 7919'),
            $this->scan('2027-03-10 18:01', null, ['other_tracking' => [$usps]]),
            $this->scan('2027-03-10 18:02', 'TBA000000000001', ['barcodes' => [['not' => 'text'], '96' . str_repeat('0', 20) . '700000000012']]),
            $this->scan('2027-03-10 18:03', '4209217394001000000000000000' . '24'),
        ], [
            $this->notice('2027-03-09 18:00', $this->ups(1)),
            $this->notice('2027-03-09 18:00', "420921731234{$usps}"),
            $this->notice('2027-03-09 18:00', '700000000012'),
            $this->notice('2027-03-09 18:00', '9400100000000000000024'),
        ]);
        $this->assertSame(['matched', 'matched', 'matched', 'matched'], $this->statuses($r['chapters'][0]));
        $this->assertSame('ok', $r['chapters'][0]['level']);
        $this->assertSame('c1', $r['chapters'][0]['rows'][0]['id'], 'a pair goes by its scan');
    }

    public function test_one_scan_matches_one_notice_and_the_nearest_in_time_wins(): void
    {
        $t = $this->ups(1);
        $a = $this->scan('2027-01-10 18:00', $t);
        $b = $this->scan('2027-01-12 18:00', $t);
        $r = $this->run_([$a, $b], [$n = $this->notice('2027-01-11 23:00', $t)]);
        $this->assertSame(['unannounced'], $this->statuses($r['chapters'][0]));
        $this->assertSame($n['id'], $r['chapters'][1]['rows'][0]['notice']['id']);
        $this->assertSame(['matched'], $this->statuses($r['chapters'][1]));
    }

    public function test_the_time_window_is_45_days_either_way(): void
    {
        foreach (['2027-01-01 18:00' => 'matched', '2026-12-31 17:59' => 'unannounced', '2027-04-01 18:00' => 'matched', '2027-04-01 18:01' => 'unannounced'] as $at => $expected) {
            $r = $this->run_([$this->scan('2027-02-15 18:00', $this->ups(1))], [$this->notice($at, $this->ups(1))], now: '2027-04-10 00:00');
            $scanRows = array_filter($r['chapters'][0]['rows'], fn ($x) => $x['scan'] && $x['status'] !== 'late');
            $this->assertSame($expected, end($scanRows)['status'], $at);
        }
    }

    public function test_the_same_ending_is_only_probable_and_only_when_nobody_else_has_it(): void
    {
        $scan = fn () => $this->scan('2027-03-10 18:00', '1ZTEST000012345678');
        $cut = fn (string $at = '2027-03-09 18:00', string $n = '12345678') => $this->notice($at, $n);
        $first = fn ($r) => $r['chapters'][0];

        $c = $first($this->run_([$scan()], [$cut()]));
        $this->assertSame([['probable'], 'amber', 1, 0, 0], [$this->statuses($c), $c['level'], $c['counts']['probable'], $c['counts']['missing'], $c['counts']['matched']]);
        $this->assertSame(['missing', 'unannounced'], $this->statuses($first($this->run_([$scan()], [$cut(n: '2345678')]))), '7 characters are never enough');
        $this->assertSame(['missing', 'unannounced'], $this->statuses($first($this->run_([$scan()], [$cut('2027-02-20 18:00')]))), 'more than 14 days apart');
        $this->assertSame(['missing', 'missing', 'unannounced'], $this->statuses($first($this->run_([$scan()], [$cut(), $cut(n: 'X12345678')]))), 'two notices end like that');
        $this->assertSame(['missing', 'unannounced', 'unannounced'], $this->statuses($first($this->run_([$scan(), $this->scan('2027-03-10 18:05', '1ZTEST999912345678')], [$cut()]))), 'two scans end like that');
        $this->assertSame(['matched', 'missing'], $this->statuses($first($this->run_([$scan()], [$cut(), $cut(n: '1ZTEST000012345678')]))), 'the exact one has it');
    }

    public function test_a_short_number_never_matches_even_when_identical(): void
    {
        $r = $this->run_([$this->scan('2027-03-10 18:00', '12345')], [$this->notice('2027-03-09 18:00', '12345')]);
        $this->assertSame(['missing', 'unannounced'], $this->statuses($r['chapters'][0]));
    }

    // ---- chapters ----------------------------------------------------------------------------

    public function test_scans_split_into_sessions_at_a_gap_over_three_hours(): void
    {
        $r = $this->run_([$this->scan('2027-03-10 18:00', 'A'), $this->scan('2027-03-10 21:00', 'B'), $this->scan('2027-03-11 00:01', 'C')], []);
        $this->assertSame(['s1', 's3'], array_column($r['chapters'], 'key'));
        $this->assertSame([2, 1], array_map(fn ($c) => $c['counts']['scanned'], $r['chapters']));
        $this->assertSame('2027-03-10T21:00:00Z', $r['chapters'][0]['last_scan_at']);
        $this->assertSame('2027-03-10T18:00:00Z', $r['chapters'][1]['from'], 'a chapter begins at the cutoff before it');
        $this->assertSame('Operator', $r['chapters'][0]['scanned_by']);
    }

    public function test_a_pickup_joins_the_first_session_from_3_h_before_to_24_h_after(): void
    {
        foreach (['2027-03-10 21:00' => true, '2027-03-10 21:01' => false, '2027-03-09 18:00' => true, '2027-03-09 17:59' => false] as $at => $joins) {
            $r = $this->run_([$this->scan('2027-03-10 18:00', 'A')], [], [$this->pickup($at, 1)]);
            $this->assertCount($joins ? 1 : 2, $r['chapters'], $at);
        }
        $r = $this->run_([$this->scan('2027-03-10 18:00', 'A'), $this->scan('2027-03-11 02:00', 'B')], [], [$this->pickup('2027-03-10 17:00')]);
        $this->assertSame([1, 0], array_map(fn ($c) => count($c['pickups']), $r['chapters']), 'the first session, not both');
    }

    public function test_several_pickups_in_one_session_add_up_and_the_latest_is_the_cutoff(): void
    {
        $scans = [$this->scan('2027-03-10 18:00', $this->ups(1)), $this->scan('2027-03-10 18:01', $this->ups(2)), $this->scan('2027-03-10 18:02', $this->ups(3))];
        $notices = [$this->notice('2027-03-09 10:00', $this->ups(1)), $this->notice('2027-03-09 10:00', $this->ups(2)), $this->notice('2027-03-10 16:00', $this->ups(3))];
        $r = $this->run_($scans, $notices, [$this->pickup('2027-03-10 17:00', 1), $this->pickup('2027-03-09 19:00', 2)]);
        $this->assertCount(1, $r['chapters']);
        $this->assertSame(['2027-03-10T17:00:00Z', 3, 'ok'], [$r['chapters'][0]['to'], $r['chapters'][0]['counts']['charged'], $r['chapters'][0]['level']]);

        $r = $this->run_($scans, $notices, [$this->pickup('2027-03-10 17:00', 1), $this->pickup('2027-03-09 19:00')]);
        $this->assertNull($r['chapters'][0]['counts']['charged'], 'one receipt is still missing: the total is not known');
    }

    public function test_a_pickup_not_scanned_yet_waits_a_day_and_then_its_packages_are_missing(): void
    {
        $data = [[], [$this->notice('2027-03-09 10:00', $this->ups(1))], [$this->pickup('2027-03-10 17:00', 1)]];
        $c = $this->run_(...$data, now: '2027-03-11 16:59')['chapters'][0];
        $this->assertSame(['p2', 'to_scan', 'pending', ['waiting']], [$c['key'], $c['state'], $c['level'], $this->statuses($c)]);
        $c = $this->run_(...$data, now: '2027-03-11 17:00')['chapters'][0];
        $this->assertSame(['to_scan', 'red', ['missing']], [$c['state'], $c['level'], $this->statuses($c)]);
    }

    public function test_notices_after_the_last_pickup_wait_in_the_open_chapter(): void
    {
        $r = $this->run_([$this->scan('2027-03-10 18:00', 'A')], [$this->notice('2027-03-10 18:00', $this->ups(8)), $this->notice('2027-03-10 18:01', $this->ups(1)), $this->notice('2027-03-11 10:00', null)]);
        $this->assertSame(['open', 'open', 'pending', ['waiting', 'waiting'], null], [$r['open']['key'], $r['open']['state'], $r['open']['level'], $this->statuses($r['open']), $r['open']['to']]);
        $this->assertSame('2027-03-10T18:00:00Z', $r['open']['from']);
        $this->assertSame(2, $r['open']['counts']['announced']);
        $empty = $this->run_([], [], first: null);
        $this->assertSame([[], 'open', 0], [$empty['chapters'], $empty['open']['key'], $empty['open']['counts']['announced']]);
    }

    // ---- the real cases ----------------------------------------------------------------------

    /** Two pickups; the second one exists only when asked. */
    public function test_handed_over_but_never_scanned_is_the_red_flag(): void
    {
        $r = $this->run_([$this->scan('2027-03-10 18:00', $this->ups(1))], [$this->notice('2027-03-09 10:00', $this->ups(1)), $n = $this->notice('2027-03-09 11:00', $this->ups(2))]);
        $c = $r['chapters'][0];
        $this->assertSame(['red', 1, 2, 1], [$c['level'], $c['counts']['missing'], $c['counts']['announced'], $c['counts']['scanned']]);
        $row = array_values(array_filter($c['rows'], fn ($x) => $x['status'] === 'missing'))[0];
        $this->assertSame(["n{$n['id']}", $this->ups(2), null, $c['key']], [$row['id'], $row['tracking'], $row['scan'], $row['chapter_key']]);
    }

    public function test_a_package_found_in_a_later_pickup_is_late_in_the_first_and_matched_in_the_second(): void
    {
        $r = $this->run_([$this->scan('2027-03-10 18:00', $this->ups(1)), $s = $this->scan('2027-03-17 18:00', $this->ups(2))],
            [$this->notice('2027-03-09 10:00', $this->ups(1)), $n = $this->notice('2027-03-09 11:00', $this->ups(2))]);
        [$a, $b] = $r['chapters'];
        $this->assertSame([['late', 'matched'], 'ok', 2, 1, 1], [$this->statuses($a), $a['level'], $a['counts']['announced'], $a['counts']['scanned'], $a['counts']['late']]);
        $late = $a['rows'][0];
        $this->assertSame(["n{$n['id']}", 's2', '2027-03-17T18:00:00Z'], [$late['id'], $late['late_chapter'], $late['scan']['created_at']]);
        $this->assertSame([['matched'], 'ok', null], [$this->statuses($b), $b['level'], $b['rows'][0]['late_chapter']]);
    }

    public function test_a_notice_long_after_the_scan_settles_it_and_is_not_waiting(): void
    {
        $scan = $this->scan('2027-03-10 18:00', $this->ups(1));
        $before = $this->run_([$scan], [])['chapters'][0];
        $this->assertSame([['unannounced'], 'amber'], [$this->statuses($before), $before['level']]);
        $r = $this->run_([$scan], [$this->notice('2027-03-25 10:00', $this->ups(1))]);
        $this->assertSame([['matched'], 'ok'], [$this->statuses($r['chapters'][0]), $r['chapters'][0]['level']]);
        $this->assertSame([[], 0], [$r['open']['rows'], $r['open']['counts']['announced']]);
    }

    public function test_the_same_number_announced_twice_is_one_package(): void
    {
        $t = $this->ups(1);
        // the reminder is nearer to the scan than the first notice, and came after another pickup
        $r = $this->run_([$this->scan('2027-03-10 18:00', $this->ups(5)), $this->scan('2027-03-17 18:00', $t)],
            [$this->notice('2027-03-09 10:00', $this->ups(5)), $this->notice('2027-03-15 10:00', $t), $this->notice('2027-03-16 10:00', $t)]);
        $c = $r['chapters'][1];
        $this->assertSame([['duplicate_notice', 'matched'], 'ok', 1, 1], [$this->statuses($c), $c['level'], $c['counts']['announced'], $c['counts']['duplicate']]);

        $c = $this->run_([$this->scan('2027-03-17 18:00', $this->ups(5))], [$this->notice('2027-03-15 10:00', $t), $this->notice('2027-03-16 10:00', $t)])['chapters'][0];
        $this->assertSame(1, $c['counts']['missing'], 'not scanned: missing once, not twice');
    }

    public function test_another_companys_package_is_unannounced_until_a_person_says_so(): void
    {
        $scans = [$this->scan('2027-03-10 18:00', $this->ups(1)), $x = $this->scan('2027-03-10 18:01', $this->ups(9))];
        $notices = [$this->notice('2027-03-09 10:00', $this->ups(1))];
        $c = $this->run_($scans, $notices)['chapters'][0];
        $this->assertSame([['matched', 'unannounced'], 'amber'], [$this->statuses($c), $c['level']]);
        $c = $this->run_($scans, $notices, [], [$this->settle($x, 'not_ours', true)])['chapters'][0];
        $this->assertSame([['matched', 'resolved'], 'ok', 1], [$this->statuses($c), $c['level'], $c['counts']['resolved']]);
        $this->assertSame(['not_ours', 'Admin'], [$c['rows'][1]['resolution']['reason'], $c['rows'][1]['resolution']['by']]);
    }

    public function test_charged_42_scanned_39_is_red_even_when_every_row_matches(): void
    {
        $scans = $notices = [];
        for ($i = 1; $i <= 39; $i++) {
            $scans[] = $this->scan('2027-03-10 18:' . str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT), $this->ups($i));
            $notices[] = $this->notice('2027-03-09 10:00', $this->ups($i));
        }
        $level = function (?int $charged) use ($scans, $notices) {
            $c = $this->run_($scans, $notices, [$this->pickup('2027-03-10 17:00', $charged)])['chapters'][0];
            $this->assertSame([39, 39, 39, 0, $charged], [$c['counts']['matched'], $c['counts']['announced'], $c['counts']['scanned'], $c['counts']['missing'], $c['counts']['charged']]);

            return $c['level'];
        };
        $this->assertSame(['red', 'ok', 'amber', 'ok'], [$level(42), $level(39), $level(38), $level(null)]);
    }

    // ---- statuses ----------------------------------------------------------------------------

    public function test_announced_within_the_hour_before_the_pickup_is_recent_until_the_next_one(): void
    {
        $scans = [$this->scan('2027-03-10 18:00', $this->ups(1))];
        $notices = [$this->notice('2027-03-09 10:00', $this->ups(1)), $this->notice('2027-03-10 16:30', $this->ups(2)), $this->notice('2027-03-10 16:00', $this->ups(3))];
        $pickup = $this->pickup('2027-03-10 17:00');
        $c = $this->run_($scans, $notices, [$pickup])['chapters'][0];
        $this->assertSame(['matched', 'missing', 'recent'], $this->statuses($c), 'exactly 60 minutes is not recent');

        $only = [$notices[0], $notices[1]];
        $this->assertSame('ok', $this->run_($scans, $only, [$pickup])['chapters'][0]['level'], 'recent is not a flag');
        $next = $this->pickup('2027-03-17 17:00');
        $this->assertSame(['matched', 'recent'], $this->statuses($this->run_($scans, $only, [$pickup, $next], now: '2027-03-17 18:00')['chapters'][0]), 'the next pickup is not scanned yet: it may be in it');
        $this->assertSame(['matched', 'missing'], $this->statuses($this->run_([...$scans, $this->scan('2027-03-17 18:00', $this->ups(7))], $only, [$pickup])['chapters'][0]));
    }

    public function test_labels_and_notices_without_a_number_are_unreadable(): void
    {
        $c = $this->run_([$this->scan('2027-03-10 18:00', $this->ups(1)), $this->scan('2027-03-10 18:01', null, ['barcodes' => ['42092173']])],
            [$this->notice('2027-03-09 10:00', $this->ups(1)), $this->notice('2027-03-09 10:00', null)])['chapters'][0];
        $this->assertSame([['matched', 'unreadable_notice', 'unreadable_scan'], 'tracking', 'amber', 2],
            [$this->statuses($c), $c['mode'], $c['level'], $c['counts']['unreadable']], 'exactly half without a number is still compared by number');
    }

    public function test_with_blank_notices_only_totals_are_compared(): void
    {
        $scans = [$this->scan('2027-03-10 18:00', $this->ups(1)), $this->scan('2027-03-10 18:01', $this->ups(2)), $this->scan('2027-03-10 18:02', $this->ups(3))];
        $notices = [$this->notice('2027-03-09 10:00', $this->ups(8)), $this->notice('2027-03-09 10:00', null), $this->notice('2027-03-09 10:01', null)];
        $go = fn ($n, $charged = null, $res = []) => $this->run_($scans, $n, [$this->pickup('2027-03-10 17:00', $charged)], $res)['chapters'][0];

        $c = $go($notices);
        $this->assertSame(['counts', 'ok', 0, 0, 3, 3], [$c['mode'], $c['level'], $c['counts']['missing'], $c['counts']['unannounced'], $c['counts']['announced'], $c['counts']['scanned']]);
        $this->assertSame(['unreadable_notice', 'unreadable_notice', 'waiting', 'waiting', 'waiting', 'waiting'], $this->statuses($c), 'nothing is called missing or unannounced');
        $this->assertSame('red', $go($notices, 4)['level']);
        $this->assertSame('amber', $go($notices, 2)['level']);
        $more = [...$notices, $extra = $this->notice('2027-03-09 10:02', null)];
        $this->assertSame('amber', $go($more)['level'], 'announced 4, scanned 3');
        $this->assertSame('ok', $go($more, null, [$this->settle($extra, 'duplicate')])['level'], 'a person explained the difference');
        $this->assertSame('amber', $go(array_slice($notices, 1))['level'], 'announced 2, scanned 3');
    }

    public function test_before_the_first_notice_there_is_nothing_to_compare(): void
    {
        $scans = [$this->scan('2027-03-10 18:00', $this->ups(1)), $this->scan('2027-03-17 18:00', $this->ups(2))];
        $notices = [$this->notice('2027-03-12 10:00', $this->ups(2))];
        $r = $this->run_($scans, $notices, first: null);
        $this->assertSame(['no_data', 'ok'], array_column($r['chapters'], 'level'));
        $this->assertSame(0, $r['chapters'][0]['counts']['unannounced']);
        $r = $this->run_($scans, $notices, [$this->pickup('2027-03-10 17:00', 5)], first: null);
        $this->assertSame('red', $r['chapters'][0]['level'], 'the receipt alone already says 4 are missing');
    }

    public function test_settled_rows_leave_the_flags_and_stay_visible(): void
    {
        $scan = $this->scan('2027-03-10 18:00', '1ZTEST000012345678');
        $gone = $this->notice('2027-03-09 10:00', $this->ups(2));
        $half = $this->notice('2027-03-09 10:00', '12345678');
        $c = $this->run_([$scan], [$gone, $half], [], [$this->settle($gone, 'with_po_box'), $this->settle($scan, 'found', true)])['chapters'][0];
        $this->assertSame([['resolved', 'resolved'], 'ok', 2, 0, 0], [$this->statuses($c), $c['level'], $c['counts']['resolved'], $c['counts']['missing'], $c['counts']['probable']]);

        $c = $this->run_([$this->scan('2027-03-10 18:00', $this->ups(2))], [$gone], [], [$this->settle($gone, 'lost')])['chapters'][0];
        $this->assertSame(['matched'], $this->statuses($c), 'it turned up after all');
        $this->assertSame('lost', $c['rows'][0]['resolution']['reason']);
    }
}
