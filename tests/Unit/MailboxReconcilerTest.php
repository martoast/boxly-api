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
        $this->assertSame([[1, 2]], array_map(fn ($c) => [count($c['pickups']), $c['counts']['scanned']], $r['chapters']), 'counted once, and the second session is of the same pickup');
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
        $this->assertSame(['no_data', 'no_data'], array_column($r['chapters'], 'level'), 'the notices began in the middle of the second one');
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

    // ---- review findings (2026-12-28) ----------------------------------------------------------

    /** @return array [scans, notices] of n packages scanned from $at on, one a minute, each announced the day before */
    private function batch(int $n, string $at, int $from = 1): array
    {
        $scans = $notices = [];
        for ($i = 0; $i < $n; $i++) {
            $scans[] = ['at' => $this->at($at) + $i * 60] + $this->scan($at, $this->ups($from + $i));
            $notices[] = ['at' => $this->at($at) - 86400] + $this->notice($at, $this->ups($from + $i));
        }

        return [$scans, $notices];
    }

    public function test_a_second_visit_without_its_receipt_does_not_switch_the_red_flag_off(): void
    {
        $two = [$this->pickup('2027-03-10 17:00', 5), $this->pickup('2027-03-10 17:30')];
        [$scans, $notices] = $this->batch(2, '2027-03-10 18:00');
        $c = $this->run_($scans, $notices, $two)['chapters'][0];
        $this->assertSame(['red', 5, 3, 1], [$c['level'], $c['counts']['charged'], $c['counts']['charged_gap'], $c['counts']['receipts_missing']]);
        [$scans, $notices] = $this->batch(6, '2027-03-10 18:00');
        $c = $this->run_($scans, $notices, $two)['chapters'][0];
        $this->assertSame(['ok', null, 0, 1], [$c['level'], $c['counts']['charged'], $c['counts']['charged_gap'], $c['counts']['receipts_missing']]);
    }

    public function test_a_label_scanned_hours_later_is_still_of_its_pickup(): void
    {
        [$scans, $notices] = $this->batch(4, '2027-03-10 18:00');
        $scans[3]['at'] = $this->at('2027-03-10 22:00');
        $r = $this->run_($scans, $notices, [$this->pickup('2027-03-10 17:30', 4)]);
        $this->assertSame([['ok', 4, 4, 0]], array_map(fn ($c) => [$c['level'], $c['counts']['charged'], $c['counts']['scanned'], $c['counts']['charged_gap']], $r['chapters']));

        // the stray scan does not close the wait for tomorrow's
        for ($i = 10; $i < 15; $i++) $notices[] = $this->notice('2027-03-10 20:00', $this->ups($i));
        $scans[3]['at'] = $this->at('2027-03-10 23:00');
        $r = $this->run_($scans, $notices, [$this->pickup('2027-03-10 17:30', 4)], now: '2027-03-11 09:00');
        $this->assertSame([['ok'], 5, 0], [array_column($r['chapters'], 'level'), $r['open']['counts']['announced'], $r['chapters'][0]['counts']['missing']]);

        // more than a day later, or after the next pickup, it is not
        $later = $this->scan('2027-03-11 17:31', $this->ups(30));
        $this->assertCount(2, $this->run_([...$scans, $later], $notices, [$this->pickup('2027-03-10 17:30', 4)])['chapters']);
        $r = $this->run_([...$scans, $this->scan('2027-03-11 12:00', $this->ups(31))], [], [$this->pickup('2027-03-10 17:30', 4), $this->pickup('2027-03-11 11:00', 1)]);
        $this->assertSame([4, 1], array_map(fn ($c) => $c['counts']['scanned'], $r['chapters']));
    }

    public function test_two_pickups_and_two_bursts_in_a_day_each_keep_their_own(): void
    {
        [$a, $na] = $this->batch(2, '2027-03-10 18:00');
        [$b, $nb] = $this->batch(1, '2027-03-10 21:30', 3);
        $r = $this->run_([...$a, ...$b], [...$na, ...$nb], [$this->pickup('2027-03-10 17:45', 2), $this->pickup('2027-03-10 20:50', 1)]);
        $this->assertSame([[2, 2, 'ok'], [1, 1, 'ok']], array_map(fn ($c) => [$c['counts']['charged'], $c['counts']['scanned'], $c['level']], $r['chapters']));

        // registered after scanning: the earlier session has no pickup of its own, so it is this one's even if tomorrow's is in reach
        [$b, $nb] = $this->batch(1, '2027-03-11 17:00', 3);
        $r = $this->run_([...$a, ...$b], [...$na, ...$nb], [$this->pickup('2027-03-10 18:30', 2), $this->pickup('2027-03-11 16:30', 1)]);
        $this->assertSame([[2, 2], [1, 1]], array_map(fn ($c) => [$c['counts']['charged'], $c['counts']['scanned']], $r['chapters']));
    }

    public function test_both_numbers_of_one_label_are_one_package(): void
    {
        $usps = '9400100000000000000017';
        $scan = $this->scan('2027-03-10 18:00', $this->ups(1), ['other_tracking' => [$usps]]);
        $both = [$this->notice('2027-03-09 18:00', $this->ups(1)), $this->notice('2027-03-09 18:00', $usps)];
        $c = $this->run_([$scan], $both, [$this->pickup('2027-03-10 17:00', 1)])['chapters'][0];
        $this->assertSame(['ok', ['duplicate_notice', 'matched'], 1, 0], [$c['level'], $this->statuses($c), $c['counts']['announced'], $c['counts']['missing']]);

        // two numbers of ONE carrier: a shipment of two boxes whose label names the master one, and the master box never came
        $scan = $this->scan('2027-03-10 18:00', $this->ups(1), ['other_tracking' => [$this->ups(2)]]);
        $c = $this->run_([$scan], [$this->notice('2027-03-09 18:00', $this->ups(1)), $this->notice('2027-03-09 18:00', $this->ups(2))])['chapters'][0];
        $this->assertSame(['red', ['matched', 'missing']], [$c['level'], $this->statuses($c)]);
    }

    public function test_a_scan_settled_as_an_extra_photo_does_not_cover_a_charged_package(): void
    {
        $scans = [$this->scan('2027-03-10 18:00', $this->ups(1)), $this->scan('2027-03-10 18:01', $this->ups(2)), $x = $this->scan('2027-03-10 18:02', null)];
        $blank = [$this->notice('2027-03-09 18:00', null), $this->notice('2027-03-09 18:01', null), $this->notice('2027-03-09 18:02', null)];
        $c = $this->run_($scans, $blank, [$this->pickup('2027-03-10 17:00', 3)], [$this->settle($x, 'duplicate', true)])['chapters'][0];
        $this->assertSame(['red', 2, 1], [$c['level'], $c['counts']['scanned'], $c['counts']['charged_gap']]);
        $this->assertContains('resolved', $this->statuses($c), 'the row stays visible');
        $c = $this->run_($scans, array_slice($blank, 1), [$this->pickup('2027-03-10 17:00', 2)], [$this->settle($x, 'duplicate', true)])['chapters'][0];
        $this->assertSame('ok', $c['level']);

        // on the notice of a pair it says nothing about the scan
        [$s, $n] = $this->batch(1, '2027-03-10 18:00', 5);
        $this->assertSame(1, $this->run_($s, $n, [], [$this->settle($n[0], 'duplicate')])['chapters'][0]['counts']['scanned']);
    }

    public function test_only_found_confirms_a_probable_pair(): void
    {
        $scan = $this->scan('2027-03-10 18:00', '1ZAAAA000012345678');
        $notice = $this->notice('2027-03-09 18:00', '1ZBBBB999912345678');
        foreach (['not_ours', 'duplicate', 'other'] as $reason) {
            $c = $this->run_([$scan], [$notice], [], [$this->settle($scan, $reason, true)])['chapters'][0];
            $this->assertSame(['red', ['missing', 'resolved']], [$c['level'], $this->statuses($c)], $reason);
        }
        $c = $this->run_([$scan], [$notice], [], [$this->settle($notice, 'with_po_box')])['chapters'][0];
        $this->assertSame(['amber', ['resolved', 'unannounced']], [$c['level'], $this->statuses($c)]);
        $c = $this->run_([$scan], [$notice], [], [$found = $this->settle($scan, 'found', true)])['chapters'][0];
        $this->assertSame(['ok', ['resolved']], [$c['level'], $this->statuses($c)]);

        // "it is ours", said of the lone scan before this notice was here, says nothing about the pair
        $c = $this->run_([$scan], [['saved_at' => $found['at'] + 60] + $notice], [], [$found])['chapters'][0];
        $this->assertSame([['probable'], null], [$this->statuses($c), $c['rows'][0]['resolution']]);
    }

    public function test_a_probable_row_carries_both_numbers(): void
    {
        $scan = $this->scan('2027-03-10 18:00', $this->ups(1), ['other_tracking' => ['1ZAAAA000012345678']]);
        $row = $this->run_([$scan], [$this->notice('2027-03-09 18:00', '1ZBBBB999912345678')])['chapters'][0]['rows'][0];
        $this->assertSame(['probable', '1ZBBBB999912345678', '1ZAAAA000012345678', $this->ups(1)],
            [$row['status'], $row['notice']['tracking'], $row['scan']['tracking'], $row['tracking']], 'the number of the label that looks like it');
    }

    public function test_a_doubt_with_a_later_pickup_shows_in_both(): void
    {
        [$scans, $notices] = $this->batch(1, '2027-03-10 18:00');
        $notices[] = $n = $this->notice('2027-03-09 18:00', '1ZBBBB999912345678');
        $scans[] = $s = $this->scan('2027-03-17 18:00', '1ZAAAA000012345678');
        [$a, $b] = $this->run_($scans, $notices)['chapters'];
        $this->assertSame(['amber', 2, 1, 'amber', 1], [$a['level'], $a['counts']['announced'], $a['counts']['probable'], $b['level'], $b['counts']['probable']]);
        $this->assertSame(["n{$n['id']}", $b['key']], [$a['rows'][0]['id'], $a['rows'][0]['late_chapter']]);
        [$a, $b] = $this->run_($scans, $notices, [], [$this->settle($s, 'found', true)])['chapters'];
        $this->assertSame(['ok', ['late', 'matched'], 'ok', ['resolved']], [$a['level'], $this->statuses($a), $b['level'], $this->statuses($b)]);
    }

    public function test_a_receipt_with_only_its_amount_counts_one_dollar_a_package(): void
    {
        [$scans, $notices] = $this->batch(2, '2027-03-10 18:00');
        $go = fn (array $p) => $this->run_($scans, $notices, [$p + $this->pickup('2027-03-10 17:00')])['chapters'][0];
        $c = $go(['charged_amount_cents' => 4200]);
        $this->assertSame(['red', 42, 40, null, 42], [$c['level'], $c['counts']['charged'], $c['counts']['charged_gap'], $c['pickups'][0]['charged_count'], $c['pickups'][0]['charged_derived']]);
        $this->assertNull($go(['charged_amount_cents' => 4250])['counts']['charged']);
        $this->assertNull($go(['charged_amount_cents' => 4200, 'currency' => 'MXN'])['counts']['charged']);
        $this->assertSame(2, $go(['charged_amount_cents' => 4200, 'charged_count' => 2])['counts']['charged']);
    }

    public function test_one_package_photographed_twice_counts_once(): void
    {
        $usps = '9400100000000000000017';
        $scans = [
            $this->scan('2027-03-10 18:00', null, ['barcodes' => [$this->ups(1), '420921731234']]), // number not read
            $this->scan('2027-03-10 18:01', $this->ups(1), ['barcodes' => [$this->ups(1), '420921731234']]),
            $this->scan('2027-03-10 18:02', $this->ups(2), ['barcodes' => [$this->ups(2), $usps, '420921731234']]),
            $this->scan('2027-03-10 18:03', $usps, ['barcodes' => [$usps, '420921731234']]), // the label's other number
        ];
        $c = $this->run_($scans, [$this->notice('2027-03-09 18:00', $this->ups(1)), $this->notice('2027-03-09 18:00', $usps)], [$this->pickup('2027-03-10 17:00', 3)])['chapters'][0];
        $this->assertSame([['duplicate_scan', 'duplicate_scan', 'matched', 'matched'], 2, 'red', 1, 2],
            [$this->statuses($c), $c['counts']['scanned'], $c['level'], $c['counts']['charged_gap'], $c['counts']['duplicate']]);
        $this->assertSame('c2', $c['rows'][1]['id'], 'the photo with a number stands for the package');
        $this->assertSame('matched', $c['rows'][1]['status']);

        // settled on either photo; the one a person called the extra never stands for it
        $c = $this->run_($scans, [], [], [$this->settle($scans[1], 'duplicate', true), $this->settle($scans[3], 'not_ours', true)])['chapters'][0];
        $this->assertSame([['duplicate_scan', 'duplicate_scan', 'resolved', 'unannounced'], 2], [$this->statuses($c), $c['counts']['scanned']]);
    }

    public function test_two_boxes_are_never_taken_for_one(): void
    {
        $scanned = fn (array ...$scans) => $this->run_($scans, [])['chapters'][0]['counts']['scanned'];
        $t = '2027-03-10 18:00';
        $this->assertSame(2, $scanned($this->scan($t, $this->ups(1), ['barcodes' => [$this->ups(1), $this->ups(2)]]), $this->scan($t, $this->ups(2), ['barcodes' => [$this->ups(2)]])), 'the neighbour is in the picture');
        $this->assertSame(2, $scanned($this->scan($t, $this->ups(1), ['other_tracking' => [$this->ups(3)]]), $this->scan($t, $this->ups(2), ['other_tracking' => [$this->ups(3)]])), 'the master number of a shipment');
        $this->assertSame(2, $scanned($this->scan($t, $this->ups(1), ['barcodes' => ['420921731234']]), $this->scan($t, $this->ups(2), ['barcodes' => ['420921731234']])), 'the same destination');
        $this->assertSame(2, $scanned($this->scan($t, $this->ups(1), ['barcodes' => ['700000000012']]), $this->scan($t, null, ['barcodes' => ['700000000012']])), 'a product code');
        $r = $this->run_([$this->scan($t, $this->ups(1)), $this->scan('2027-03-12 18:00', $this->ups(1))], []);
        $this->assertSame([1, 1], array_map(fn ($c) => $c['counts']['scanned'], $r['chapters']), 'another pickup is another matter');
    }

    public function test_without_a_registered_pickup_the_last_three_hours_may_be_of_the_next(): void
    {
        [$scans, $notices] = $this->batch(1, '2027-03-10 18:00');
        $notices[] = $this->notice('2027-03-10 16:00', $this->ups(5));
        $of = fn (array $s, array $p = []) => $this->statuses($this->run_($s, $notices, $p)['chapters'][0]);
        $this->assertSame(['matched', 'recent'], $of($scans));
        $this->assertSame(['matched', 'missing'], $of($scans, [$this->pickup('2027-03-10 17:30')]), 'registered: one hour, as before');
        $this->assertSame(['matched', 'missing'], $of([...$scans, $this->scan('2027-03-17 18:00', $this->ups(9))]), 'the next one did not bring it');
    }

    public function test_nothing_is_missing_while_san_diego_is_still_scanning(): void
    {
        [$scans, $notices] = $this->batch(40, '2027-03-10 18:00');
        $half = array_slice($scans, 0, 5); // the last at 18:04
        $pickup = [$this->pickup('2027-03-10 17:00', 40)];
        $c = $this->run_($half, $notices, $pickup, now: '2027-03-10 18:33')['chapters'][0];
        $this->assertSame(['to_scan', 'pending', 0, 5], [$c['state'], $c['level'], $c['counts']['missing'], $c['counts']['scanned']]);
        $this->assertSame(['matched' => 5, 'waiting' => 35], array_count_values($this->statuses($c)));
        $c = $this->run_($half, $notices, $pickup, now: '2027-03-10 18:34')['chapters'][0];
        $this->assertSame(['closed', 'red', 35, 35], [$c['state'], $c['level'], $c['counts']['missing'], $c['counts']['charged_gap']]);
    }

    public function test_the_chapter_in_which_notices_began_says_nothing_about_unannounced_but_does_about_missing(): void
    {
        $scans = [$this->scan('2027-03-03 18:00', $this->ups(9)), ...($b = $this->batch(3, '2027-03-10 18:00'))[0]];
        $go = fn (array $n, ?int $charged = null) => $this->run_($scans, $n, [$this->pickup('2027-03-10 17:00', $charged)], first: '2027-03-08 00:00')['chapters'][1];
        $c = $go([$b[1][0]]);
        $this->assertSame(['no_data', 0, ['matched', 'waiting', 'waiting']], [$c['level'], $c['counts']['unannounced'], $this->statuses($c)]);
        $this->assertSame('red', $go([$b[1][0]], 5)['level']);
        $c = $go([$b[1][0], $this->notice('2027-03-09 12:00', $this->ups(7))]);
        $this->assertSame(['red', 'tracking', 1, 0], [$c['level'], $c['mode'], $c['counts']['missing'], $c['counts']['unannounced']]);
    }

    public function test_a_charge_a_person_explained_is_no_longer_red(): void
    {
        [$scans, $notices] = $this->batch(38, '2027-03-10 18:00');
        $gone = [$this->notice('2027-03-09 18:00', $this->ups(50)), $this->notice('2027-03-09 18:00', $this->ups(51))];
        $go = fn (array $res, array $p = []) => $this->run_($scans, [...$notices, ...$gone], [$p + $this->pickup('2027-03-10 17:00', 40)], $res)['chapters'][0];
        $c = $go([$this->settle($gone[0], 'with_po_box'), $this->settle($gone[1], 'lost')]);
        $this->assertSame(['ok', 40, 38, 0], [$c['level'], $c['counts']['charged'], $c['counts']['scanned'], $c['counts']['charged_gap']]);
        $c = $go([$this->settle($gone[0], 'with_po_box'), $this->settle($gone[1], 'duplicate')]);
        $this->assertSame(['red', 1], [$c['level'], $c['counts']['charged_gap']], 'a repeated notice does not explain a charge');

        // no row behind it: settled on the pickup, for that many
        $c = $this->run_($scans, $notices, [['gap_settled' => 2, 'gap_note' => 'x'] + $this->pickup('2027-03-10 17:00', 40)])['chapters'][0];
        $this->assertSame(['ok', 0, 2], [$c['level'], $c['counts']['charged_gap'], $c['pickups'][0]['gap_settled']]);
        $this->assertSame('red', $this->run_($scans, $notices, [['gap_settled' => 2] + $this->pickup('2027-03-10 17:00', 41)])['chapters'][0]['level']);
    }

    public function test_one_misread_character_is_offered_only_when_switched_on(): void
    {
        $scan = $this->scan('2027-03-10 18:00', '1ZTEST000012345678');
        $go = fn (array $scans, array $notices, bool $on = true) => $this->statuses(MailboxReconciler::reconcile($scans, $notices, [], [], $this->at(self::NOW), 0, $on)['chapters'][0]);
        $like = fn (string $t, string $at = '2027-03-09 18:00') => $this->notice($at, $t);
        $this->assertSame(['missing', 'unannounced'], $go([$scan], [$like('1ZTEST000012345618')], false));
        $this->assertSame(['probable'], $go([$scan], [$like('1ZTEST000012345618')]));
        $this->assertSame(['missing', 'unannounced'], $go([$scan], [$like('1ZTEST000012345611')]), 'two characters');
        $this->assertSame(['missing', 'unannounced'], $go([$scan], [$like('1ZTEST000012345618', '2027-02-20 18:00')]), 'over 14 days');
        $this->assertSame(['missing', 'missing', 'unannounced'], $go([$scan], [$like('1ZTEST000012345618'), $like('1ZTEST000012345628')]), 'two it could be');
        $this->assertSame(['matched', 'missing'], $go([$scan], [$like('1ZTEST000012345618'), $like('1ZTEST000012345678')]), 'the label has its own notice');
    }

    // ---- receipts (round 2) ------------------------------------------------------------------

    private function receipt(string $at, ?int $charged): array
    {
        return ['source' => 'receipt'] + $this->pickup($at, $charged);
    }

    private function many(int $n, string $from, bool $scans, bool $numbers = false, int $first = 1): array
    {
        return array_map(function ($i) use ($from, $scans, $numbers, $first) {
            $at = gmdate('Y-m-d H:i:s', $this->at($from) + 20 * $i);

            return $scans ? $this->scan($at, $this->ups($first + $i)) : $this->notice($at, $numbers ? $this->ups($first + $i) : null);
        }, range(0, $n - 1));
    }

    private function last(array $r): array
    {
        $c = end($r['chapters']);

        return [$c['level'], $c['reasons']];
    }

    public function test_never_green_without_a_receipt_once_receipts_arrive(): void
    {
        $first = $this->receipt('2027-03-01 18:00', 1);
        $old = $this->scan('2027-03-01 18:01', 'X');
        foreach ([true, false] as $numbers) {
            $this->id = 10;
            [$scans, $notices] = [[$old, ...$this->many(3, '2027-03-10 18:00', true)], [$this->notice('2027-03-01 10:00', null), ...$this->many(3, '2027-03-09 18:00', false, $numbers)]];
            $see = fn (string $now, array $more = []) => $this->last($this->run_($scans, $notices, [$first, ...$more], now: $now));
            $this->assertSame(['pending', []], $see('2027-03-10 18:20'), 'still scanning');
            $this->assertSame(['pending', ['awaiting_receipt']], $see('2027-03-10 18:40'));
            $this->assertSame(['pending', ['awaiting_receipt']], $see('2027-03-11 18:00'));
            $this->assertSame(['amber', ['no_receipt']], $see('2027-03-11 18:01'), 'a day after the last scan');
            $this->assertSame(['amber', ['no_receipt']], $see('2027-03-11 18:01', [$this->pickup('2027-03-10 17:50')]), 'typed by hand without a count is no receipt');
            $this->assertSame(['ok', []], $see('2027-03-11 18:01', [$this->receipt('2027-03-10 18:02', 3)]), 'it came, paid two minutes after the first scan');
            $this->assertSame(['ok', []], $see('2027-03-11 18:01', [$this->receipt('2027-03-10 20:59', 3)]), 'paid hours after the scans');
        }
        $r = $this->run_($scans, $notices, [$this->receipt('2027-03-12 18:00', 1)], now: '2027-03-11 18:01');
        $this->assertSame(['ok', []], [$r['chapters'][1]['level'], $r['chapters'][1]['reasons']], 'before the first receipt nobody expected one');
    }

    public function test_a_missing_package_is_red_before_its_receipt_comes(): void
    {
        $scans = $this->many(2, '2027-03-10 18:00', true);
        $notices = $this->many(3, '2027-03-09 18:00', false, true);
        $c = $this->run_($scans, $notices, [$this->receipt('2027-03-01 18:00', 1)], now: '2027-03-10 19:00')['chapters'];
        $this->assertSame(['red', ['missing', 'awaiting_receipt']], $this->last(['chapters' => $c]));
    }

    public function test_two_receipts_in_one_session_are_told_apart(): void
    {
        // paid on two days, scanned together: 9 + 14 announced without numbers
        $notices = [...$this->many(9, '2027-03-09 18:00', false), ...$this->many(14, '2027-03-10 18:00', false)];
        $c = $this->run_($this->many(6, '2027-03-10 21:20', true), $notices, [$this->receipt('2027-03-10 01:17', 9), $this->receipt('2027-03-10 21:02', 14)])['chapters'];
        $this->assertCount(1, $c);
        $this->assertSame([[9, 9, null], [14, 14, null]], array_map(fn ($p) => [$p['charged_count'], $p['announced'], $p['found']], $c[0]['pickups']), 'without numbers the scans are not split');
        $this->assertSame([23, 6, 'red', ['charged_gap', 'announced_differs']], [$c[0]['counts']['charged'], $c[0]['counts']['scanned'], $c[0]['level'], $c[0]['reasons']]);

        // minutes apart, with numbers: 3 + 2, and the second receipt lacks one
        $notices = [...$this->many(3, '2027-03-10 18:00', false, true), ...$this->many(2, '2027-03-10 20:05', false, true, 4)];
        $c = $this->run_($this->many(4, '2027-03-10 20:00', true), $notices, [$this->receipt('2027-03-10 20:04', 3), $this->receipt('2027-03-10 22:13', 2)], now: '2027-03-12 20:00')['chapters'];
        $this->assertSame([[3, 3, []], [2, 1, [$this->ups(5)]]], array_map(fn ($p) => [$p['announced'], $p['found'], $p['missing']], $c[0]['pickups']));
    }

    public function test_one_notice_more_or_less_is_normal_when_all_that_was_charged_is_here(): void
    {
        foreach ([[3, 'ok'], [4, 'ok'], [2, 'ok'], [5, 'amber'], [1, 'amber']] as [$announced, $level]) {
            $c = $this->run_($this->many(3, '2027-03-10 18:00', true), $this->many($announced, '2027-03-09 18:00', false), [$this->receipt('2027-03-10 18:05', 3)])['chapters'][0];
            $this->assertSame($level, $c['level'], "announced {$announced}, no numbers");
        }
        $three = $this->many(3, '2027-03-10 18:00', true);
        $c = $this->run_($three, $this->many(2, '2027-03-09 18:00', false, true), [$this->receipt('2027-03-10 18:05', 3)])['chapters'][0];
        $this->assertSame(['ok', 1], [$c['level'], $c['counts']['unannounced']], 'one was not announced');
        $extra = $this->many(4, '2027-03-09 18:00', false, true);
        $receipt = $this->receipt('2027-03-10 18:05', 3);
        $c = $this->run_($three, $extra, [$receipt])['chapters'][0];
        $this->assertSame(['ok', 0], [$c['level'], $c['counts']['missing']], 'announced while paying: it comes in the next one');
        $c = $this->run_([...$three, $this->scan('2027-03-12 18:00', 'X')], $extra, [$receipt, $this->receipt('2027-03-12 18:01', 1)])['chapters'][0];
        $this->assertSame(['red', 1], [$c['level'], $c['counts']['missing']], '…and it did not');
        $c = $this->run_($three, $extra, [$this->receipt('2027-03-10 18:05', 4)])['chapters'][0];
        $this->assertSame('red', $c['level'], 'charged and not here');
    }

    public function test_paid_and_scanned_two_days_later_is_one_pickup(): void
    {
        $paid = $this->receipt('2027-03-10 21:41', 6);
        $c = $this->run_([], [], [$paid], now: '2027-03-11 21:41')['chapters'];
        $this->assertSame(["p{$paid['id']}", 'red', ['charged_gap', 'not_scanned']], [$c[0]['key'], $c[0]['level'], $c[0]['reasons']]);
        $scans = $this->many(6, '2027-03-12 21:00', true);
        $c = $this->run_($scans, $this->many(6, '2027-03-10 18:00', false), [$paid])['chapters'];
        $this->assertSame([1, "s{$scans[0]['id']}", 'ok'], [count($c), $c[0]['key'], $c[0]['level']]);
        $this->assertCount(2, $this->run_($scans, [], [$paid, $this->receipt('2027-03-12 21:10', 6)])['chapters'], 'those have their own receipt');
        $this->assertCount(2, $this->run_($this->many(8, '2027-03-12 21:00', true), [], [$paid])['chapters'], 'more than it was charged for: another pickup');
        $this->assertCount(2, $this->run_($this->many(6, '2027-03-13 21:42', true), [], [$paid])['chapters'], 'three days');
    }

    public function test_the_next_days_visit_without_its_receipt_does_not_hide_in_the_one_before(): void
    {
        $scans = [...$this->many(3, '2027-03-10 22:00', true), ...$this->many(2, '2027-03-11 20:40', true, first: 50)];
        $notices = [...$this->many(3, '2027-03-10 18:00', false), ...$this->many(2, '2027-03-11 18:00', false)];
        $c = $this->run_($scans, $notices, [$this->receipt('2027-03-10 22:02', 3)])['chapters'];
        $this->assertSame([['ok', []], ['amber', ['no_receipt']]], array_map(fn ($c) => [$c['level'], $c['reasons']], $c));
        // two of the five charged, scanned the next day: they are of that one
        $c = $this->run_($scans, $notices, [$this->receipt('2027-03-10 22:02', 5)])['chapters'];
        $this->assertSame([1, 5], [count($c), $c[0]['counts']['scanned']]);
    }

    // ---- it got to Tijuana -------------------------------------------------------------------

    private function withTijuana(array $scans, array $notices, array $pickups, array $tijuana, array $resolutions = [], string $now = self::NOW): array
    {
        return MailboxReconciler::reconcile($scans, $notices, $pickups, $resolutions, $this->at($now), $this->at('2026-01-01 00:00'), false, null, $tijuana)['chapters'];
    }

    public function test_a_missing_package_scanned_in_tijuana_is_not_missing(): void
    {
        $scans = $this->many(3, '2027-03-10 18:00', true);
        $notices = $this->many(5, '2027-03-09 18:00', false, true);
        $paid = $this->receipt('2027-03-10 18:05', 5);
        $t = [$this->scan('2027-03-12 20:00', $this->ups(4), ['image_url' => 'https://img.test/t.jpg', 'recipient_name' => 'Somebody'])];
        $c = $this->withTijuana($scans, $notices, [$paid], $t)[0];
        $this->assertSame(['red', ['missing', 'charged_gap', 'not_scanned_in_san_diego'], 1, 1, 1, 3], [$c['level'], $c['reasons'], $c['counts']['missing'], $c['counts']['in_tijuana'], $c['counts']['charged_gap'], $c['counts']['scanned']]);
        $row = array_values(array_filter($c['rows'], fn ($r) => $r['status'] === 'in_tijuana'))[0];
        $this->assertSame([['id' => $t[0]['id'], 'created_at' => '2027-03-12T20:00:00Z'], 'https://img.test/t.jpg', null, null, "n{$notices[3]['id']}"], [$row['tijuana'], $row['image_url'], $row['scan'], $row['recipient_name'], $row['id']]);
        $this->assertSame([[1, [$this->ups(5)]]], array_map(fn ($p) => [$p['in_tijuana'], $p['missing']], $c['pickups']));

        // the other one too, by its barcode: amber, and nothing is missing
        $c = $this->withTijuana($scans, $notices, [$paid], [...$t, $this->scan('2027-03-13 20:00', null, ['barcodes' => [$this->ups(5)]])])[0];
        $this->assertSame(['amber', ['not_scanned_in_san_diego'], 0, 0, 2], [$c['level'], $c['reasons'], $c['counts']['missing'], $c['counts']['charged_gap'], $c['counts']['in_tijuana']]);
    }

    public function test_what_does_not_count_as_reaching_tijuana(): void
    {
        $notice = $this->notice('2027-03-09 18:00', $this->ups(1));
        $other = $this->scan('2027-03-10 18:00', $this->ups(90));
        $see = fn (array $tijuana, array $scans = [], array $notices = []) => $this->statuses($this->withTijuana([$other, ...$scans], [$notice, ...$notices], [], $tijuana)[0]);
        $this->assertSame(['in_tijuana', 'unannounced'], $see([$this->scan('2027-03-12 18:00', $this->ups(1))]));
        $this->assertSame(['missing', 'unannounced'], $see([$this->scan('2027-03-09 17:59', $this->ups(1))]), 'scanned before it was announced');
        $this->assertSame(['missing', 'unannounced'], $see([$this->scan('2027-04-23 18:01', $this->ups(1))]), 'more than 45 days');
        $this->assertSame(['missing', 'unannounced'], $see([$this->scan('2027-03-12 18:00', '9' . substr($this->ups(1), 1))]), 'the same ending is not enough');
        $this->assertSame(['matched', 'unannounced'], $see([$this->scan('2027-03-12 18:00', $this->ups(1))], [$this->scan('2027-03-10 18:01', $this->ups(1))]), 'San Diego goes first');
        $this->assertSame(['in_tijuana', 'missing', 'unannounced'], $see([$this->scan('2027-03-12 18:00', $this->ups(1), ['other_tracking' => [$this->ups(2)]])], [], [$this->notice('2027-03-09 19:00', $this->ups(2))]), 'one label, one package');
    }

    public function test_totals_waiting_packages_and_pickups_that_went_straight_to_tijuana(): void
    {
        // half of them without a number: totals, as before
        $scans = $this->many(1, '2027-03-10 18:00', true);
        $notices = [$this->notice('2027-03-09 18:00', $this->ups(9)), ...$this->many(2, '2027-03-09 19:00', false)];
        $t = [$this->scan('2027-03-12 20:00', $this->ups(9))];
        $c = $this->withTijuana($scans, $notices, [$this->receipt('2027-03-10 18:05', 3)], $t)[0];
        $this->assertSame(['counts', 'red', 0, 2], [$c['mode'], $c['level'], $c['counts']['in_tijuana'], $c['counts']['charged_gap']]);

        // paid, never scanned in San Diego: all of it, and then all but one, was scanned in Tijuana
        $notices = $this->many(3, '2027-03-09 18:00', false, true);
        $paid = $this->receipt('2027-03-10 18:05', 3);
        $all = $this->many(3, '2027-03-12 18:00', true);
        $c = $this->withTijuana([], $notices, [$paid], $all)[0];
        $this->assertSame(['amber', ['not_scanned_in_san_diego']], [$c['level'], $c['reasons']]);
        $c = $this->withTijuana([], $notices, [$paid], array_slice($all, 0, 2))[0];
        $this->assertSame(['red', ['missing', 'charged_gap', 'not_scanned', 'not_scanned_in_san_diego'], 1], [$c['level'], $c['reasons'], $c['counts']['charged_gap']]);
        $this->assertSame(['waiting', 'waiting', 'waiting'], $this->statuses($this->withTijuana([], $notices, [$paid], $all, [], '2027-03-11 12:00')[0]), 'still to be scanned');
    }

    public function test_in_tijuana_with_the_normal_difference_of_one_and_with_a_reason_given_before(): void
    {
        $scans = $this->many(3, '2027-03-10 18:00', true);
        $notices = $this->many(5, '2027-03-09 18:00', false, true);
        $t = [$this->scan('2027-03-12 20:00', $this->ups(4))];
        $c = $this->withTijuana($scans, $notices, [$this->receipt('2027-03-10 18:05', 4)], $t)[0];
        $this->assertSame(['amber', ['not_scanned_in_san_diego'], 0], [$c['level'], $c['reasons'], $c['counts']['missing']], '5 announced, 4 charged, 3 + 1 arrived');
        $c = $this->withTijuana($scans, $notices, [$this->receipt('2027-03-10 18:05', 5)], $t, [$this->settle($notices[3], 'other')])[0];
        $this->assertSame([1, 0, 1], [$c['counts']['in_tijuana'], $c['counts']['resolved'], $c['counts']['charged_gap']], 'where it is beats what somebody guessed');
    }

    // ---- guided pickups ----------------------------------------------------------------------

    private function visit(string $at, ?string $finished, ?int $counted, ?int $left = null, ?int $pickup = null): array
    {
        return ['id' => ++$this->id, 'at' => $this->at($at), 'finished' => $finished ? $this->at($finished) : null, 'counted' => $counted, 'left_count' => $left, 'pickup_id' => $pickup];
    }

    private function guided(array $scans, array $pickups, array $visits, string $now, array $notices = []): array
    {
        return MailboxReconciler::reconcile($scans, $notices, $pickups, [], $this->at($now), $this->at('2026-01-01 00:00'), visits: $visits)['chapters'];
    }

    public function test_a_guided_pickup_is_one_session_whatever_the_pause(): void
    {
        $v = $this->visit('2027-03-02 10:00', '2027-03-02 16:00', 3, 0);
        $w = ['visit_id' => $v['id']];
        $scans = [$this->scan('2027-03-02 10:10', $this->ups(1), $w), $this->scan('2027-03-02 13:30', $this->ups(2)), $this->scan('2027-03-02 15:50', $this->ups(3), $w),
            $this->scan('2027-03-02 19:30', $this->ups(4))]; // over 3 h after it: another one
        $c = $this->guided($scans, [], [$v], '2027-03-02 23:00');
        $this->assertSame([3, 1], array_map(fn ($x) => $x['counts']['scanned'], $c));
        $this->assertSame([2, 0], [$c[0]['visits'][0]['scanned'], count($c[1]['visits'])]);
        foreach ($scans as &$s) unset($s['visit_id']);
        $this->assertSame([1, 2, 1], array_map(fn ($x) => $x['counts']['scanned'], $this->guided($scans, [], [], '2027-03-02 23:00')), 'without the visit');
    }

    public function test_its_receipt_joins_its_scans(): void
    {
        $p = $this->pickup('2027-03-02 14:30', 2); // over 3 h after the first label
        $v = $this->visit('2027-03-02 10:00', '2027-03-02 15:10', 2, 0, $p['id']);
        $w = ['visit_id' => $v['id']];
        $c = $this->guided([$this->scan('2027-03-02 10:10', null, $w), $this->scan('2027-03-02 15:00', null, $w)], [$p], [$v], '2027-03-02 15:11');
        $this->assertCount(1, $c);
        $this->assertSame([2, 2, 'closed'], [$c[0]['counts']['charged'], $c[0]['counts']['scanned'], $c[0]['state']]);
    }

    public function test_when_a_guided_pickup_is_over(): void
    {
        $state = function (?string $finished, int $left, string $now) {
            $v = $this->visit('2027-03-02 10:00', $finished, 3, $finished ? $left : null);

            return $this->guided([$this->scan('2027-03-02 10:10', null, ['visit_id' => $v['id']]), $this->scan('2027-03-02 10:11', null, ['visit_id' => $v['id']])], [], [$v], $now)[0]['state'];
        };
        $this->assertSame('to_scan', $state(null, 0, '2027-03-02 21:59'));
        $this->assertSame('closed', $state(null, 0, '2027-03-02 22:00'), '12 hours');
        $this->assertSame('closed', $state('2027-03-02 10:12', 1, '2027-03-02 10:12'));
        $this->assertSame('to_scan', $state('2027-03-02 10:12', 0, '2027-03-02 10:41'), 'one label is still on the phone');
        $this->assertSame('closed', $state('2027-03-02 10:12', 0, '2027-03-02 10:42'));
    }
}
