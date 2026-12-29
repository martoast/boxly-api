<?php

namespace Tests\Feature;

use App\Mail\MailboxAlertMail;
use App\Models\LabelScan;
use App\Models\MailboxAlert;
use App\Models\MailboxNotice;
use App\Models\MailboxPickup;
use App\Models\MailboxResolution;
use App\Services\MailboxAlerts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\LiveShoppingTestCase;

/**
 * boxly:mailbox-alerts: who is told, when, and only once. Times are UTC; San Diego is 8 hours behind (7 from 2027-03-14).
 *
 *   vendor/bin/phpunit tests/Feature/MailboxAlertsTest.php
 */
class MailboxAlertsTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_10_07_000000_create_label_scans_table.php', '2026_10_09_000000_add_warehouse_locations.php', '2026_12_28_000000_create_mailbox_notices_table.php',
            '2026_12_28_010000_create_mailbox_pickups_table.php', '2026_12_28_020000_create_mailbox_resolutions_table.php', '2026_12_29_000000_create_mailbox_alerts_table.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        config(['mailbox.alert_email' => 'team@example.test', 'app.frontend_url' => 'https://app.test']);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scans(string $from, int $n, bool $numbers = false): array
    {
        return array_map(function ($i) use ($from, $numbers) {
            $s = new LabelScan(['location' => 'san_diego', 'tracking_number' => $this->ups($numbers ? $i : 500 + LabelScan::count()), 'recipient_name' => 'Somebody Private']);
            $s->created_at = $s->updated_at = Carbon::parse($from)->addSeconds(20 * $i);
            $s->save();

            return $s;
        }, range(1, $n));
    }

    private function notices(string $from, int $n, bool $numbers = false): void
    {
        foreach (range(1, $n) as $i) {
            MailboxNotice::create(['source' => 'whatsapp', 'external_id' => uniqid('', true), 'received_at' => Carbon::parse($from)->addMinutes($i), 'tracking_number' => $numbers ? $this->ups($i) : null]);
        }
    }

    private function ups(int $n): string
    {
        return '1ZTEST' . str_pad((string) ($n * 7919), 12, '0', STR_PAD_LEFT);
    }

    private function receipt(string $at, ?int $n): MailboxPickup
    {
        return MailboxPickup::create(['picked_up_at' => $at, 'charged_count' => $n, 'source' => 'receipt', 'external_id' => uniqid('', true)]);
    }

    /** Runs the command at that moment; the subjects of the mails that went out in it. */
    private function at(string $time, string $options = ''): array
    {
        Carbon::setTestNow($time);
        $before = Mail::sent(MailboxAlertMail::class)->count();
        $this->artisan("boxly:mailbox-alerts {$options}")->run();

        return Mail::sent(MailboxAlertMail::class)->slice($before)->map(fn ($m) => $m->alert['subject'])->values()->all();
    }

    /** Alerts are on, with a quiet history behind them. */
    private function began(string $at = '2027-03-01 20:00'): void
    {
        $this->notices('2027-02-27 18:00', 2);
        $this->receipt('2027-02-27 20:00', 2);
        $this->scans('2027-02-27 19:55', 2);
        $this->assertSame([], $this->at($at));
    }

    // ---- a pickup ----------------------------------------------------------------------------

    public function test_a_pickup_with_packages_missing_is_told_once_whatever_changes_later(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 42);
        $this->scans('2027-03-02 23:26', 39);
        $r = $this->receipt('2027-03-02 23:28', 42);
        $this->assertSame([], $this->at('2027-03-02 23:50'), 'still scanning');
        $this->assertSame(['Faltan 3 paquetes de la recolección del 2 mar'], $this->at('2027-03-03 00:10'));
        $this->assertSame([], $this->at('2027-03-03 00:20'));
        $r->update(['charged_count' => 45, 'picked_up_at' => '2027-03-02 23:29']);
        $this->assertSame([], $this->at('2027-03-03 00:30'), 'the receipt was edited');
        LabelScan::orderBy('id')->skip(2)->first()->delete(); // its first scan: the key changes
        $this->assertSame([], $this->at('2027-03-03 00:40'));

        $a = Mail::sent(MailboxAlertMail::class)->first();
        $this->assertTrue($a->hasTo('team@example.test'));
        $this->assertSame(['Avisados' => 42, 'Cobrados' => 42, 'Escaneados' => 39], $a->alert['counts']);
        $html = $a->render();
        $this->assertStringContainsString("https://app.test/app/admin/mailbox-check?c=p{$r->id}", $html);
        $this->assertStringContainsString('solo podemos comparar los totales', $html);
        $this->assertStringNotContainsString('Somebody', $html);
    }

    public function test_the_missing_numbers_are_in_the_mail_when_they_are_known(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 5, true);
        $this->scans('2027-03-02 23:26', 4, true);
        $this->receipt('2027-03-02 23:28', 5);
        $this->assertSame(['Falta 1 paquete de la recolección del 2 mar'], $this->at('2027-03-03 01:00'));
        $a = Mail::sent(MailboxAlertMail::class)->first();
        $this->assertSame([$this->ups(5)], $a->alert['missing']);
        $this->assertStringNotContainsString('totales', $a->render());

        // announced minutes before paying: the screen says "maybe in the next one", but it was charged
        $this->notices('2027-03-03 22:55', 1);
        MailboxNotice::orderByDesc('id')->first()->update(['tracking_number' => $this->ups(900)]);
        $this->scans('2027-03-03 23:26', 4);
        $this->receipt('2027-03-03 23:28', 5);
        foreach (LabelScan::orderByDesc('id')->limit(4)->get() as $s) MailboxNotice::create(['source' => 'whatsapp', 'external_id' => uniqid('', true), 'received_at' => '2027-03-03 18:00', 'tracking_number' => $s->tracking_number]);
        $this->assertCount(1, $this->at('2027-03-04 01:00'));
        $this->assertSame([$this->ups(900)], Mail::sent(MailboxAlertMail::class)->last()->alert['missing']);
    }

    public function test_a_pickup_that_adds_up_or_is_fixed_in_time_sends_nothing(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 5, true);
        $this->scans('2027-03-02 23:26', 4, true);
        $this->assertSame([], $this->at('2027-03-03 01:00'), 'red already, but the receipt may still come and say more');
        $this->receipt('2027-03-02 23:28', 5);
        MailboxResolution::create(['notice_id' => MailboxNotice::orderByDesc('id')->first()->id, 'reason' => 'with_po_box']);
        $this->assertSame([], $this->at('2027-03-03 01:10'));
        $this->assertSame([], $this->at('2027-03-04 23:00'));
    }

    public function test_no_receipt_after_a_day_and_the_one_that_comes_later_is_of_the_same_pickup(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 8);
        $this->scans('2027-03-02 23:26', 8);
        $this->assertSame([], $this->at('2027-03-03 23:20'));
        $this->assertSame(['No llegó el recibo de la recolección del 2 mar'], $this->at('2027-03-03 23:40'));
        $this->assertSame('—', Mail::sent(MailboxAlertMail::class)->first()->alert['counts']['Cobrados']);
        $this->assertSame([], $this->at('2027-03-03 23:50'));

        // it came, and three are missing: one second mail, never a third
        $r = $this->receipt('2027-03-02 23:30', 11);
        $this->assertSame(['Faltan 3 paquetes de la recolección del 2 mar'], $this->at('2027-03-04 00:00'));
        $this->assertSame('Ya llegó el recibo que faltaba.', Mail::sent(MailboxAlertMail::class)->last()->alert['lines'][0]);
        $this->assertSame(1, MailboxAlert::where('event_key', 'like', 'late_receipt:pickup:s%')->where('status', 'sent')->count());
        $this->assertSame([], $this->at('2027-03-04 00:10'));
        $r->update(['charged_count' => 13]);
        $this->assertSame([], $this->at('2027-03-04 00:20'), 'edited');
        $r->delete();
        $this->receipt('2027-03-02 23:31', 12);
        $this->assertSame([], $this->at('2027-03-04 00:30'), 'the same receipt under another id');
    }

    public function test_a_late_receipt_that_adds_up_or_comes_after_three_days_sends_nothing(): void
    {
        foreach (['2027-03-04 00:00' => 8, '2027-03-05 23:40' => 11] as $comes => $charged) {
            foreach ([MailboxAlert::class, MailboxPickup::class, MailboxNotice::class, LabelScan::class] as $m) $m::query()->delete();
            $this->began();
            $this->notices('2027-03-02 18:00', 8);
            $this->scans('2027-03-02 23:26', 8);
            $this->assertCount(1, $this->at('2027-03-03 23:40'));
            $this->notices('2027-03-04 18:00', 1);
            $this->receipt('2027-03-02 23:30', $charged);
            $this->assertSame([], $this->at($comes), "{$charged} charged");
        }
    }

    public function test_the_second_mail_for_a_visit_typed_by_hand_and_when_sending_fails(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 8);
        $this->scans('2027-03-02 23:26', 8);
        $p = MailboxPickup::create(['picked_up_at' => '2027-03-02 23:20']); // "I do not have the receipt"
        $this->assertSame(['No llegó el recibo de la recolección del 2 mar'], $this->at('2027-03-03 23:40'));
        $p->update(['source' => 'receipt', 'charged_count' => 10]); // the receipt joins it
        $fake = Mail::getFacadeRoot();
        Mail::swap($broken = \Mockery::mock());
        $broken->shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        Carbon::setTestNow('2027-03-04 00:00');
        $this->artisan('boxly:mailbox-alerts')->assertFailed()->run();
        Mail::swap($fake);
        $this->assertSame(['Faltan 2 paquetes de la recolección del 2 mar'], $this->at('2027-03-04 00:10'));
        $this->assertSame([], $this->at('2027-03-04 00:20'));
    }

    public function test_missing_packages_told_without_a_receipt_are_not_told_again_when_it_comes(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 5, true);
        $this->scans('2027-03-02 23:26', 4, true);
        $this->assertSame(['Falta 1 paquete de la recolección del 2 mar'], $this->at('2027-03-03 23:40'));
        $this->receipt('2027-03-02 23:30', 5);
        $this->assertSame([], $this->at('2027-03-04 00:00'));
    }

    public function test_paid_and_never_scanned_then_scanned_two_days_later(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 6);
        $this->receipt('2027-03-02 21:41', 6);
        $this->assertSame([], $this->at('2027-03-03 21:30'));
        $this->assertSame(['No se ha escaneado la recolección del 2 mar (6 paquetes)'], $this->at('2027-03-03 21:50'));
        $this->scans('2027-03-04 21:00', 5);
        $this->assertSame([], $this->at('2027-03-04 22:00'), 'p.. became s.., one is still missing: the same pickup');
        // those scans turn out to be of another visit, with its own receipt
        $this->notices('2027-03-04 18:00', 7);
        $this->receipt('2027-03-04 21:05', 7);
        $this->assertSame(['Faltan 2 paquetes de la recolección del 4 mar'], $this->at('2027-03-04 22:10'));
    }

    public function test_two_receipts_scanned_together_are_one_mail_with_both(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 9);
        $this->receipt('2027-03-03 01:17', 9);
        $this->notices('2027-03-03 18:00', 14);
        $this->receipt('2027-03-03 21:02', 14);
        $this->scans('2027-03-03 21:20', 6);
        $this->assertSame(['Faltan 17 paquetes de la recolección del 3 mar'], $this->at('2027-03-03 22:00'));
        $this->assertSame(['2 mar, 5:17 p.m.: cobrados 9, avisados 9', '3 mar, 1:02 p.m.: cobrados 14, avisados 14'], Mail::sent(MailboxAlertMail::class)->first()->alert['receipts']);
        $this->assertSame([], $this->at('2027-03-04 02:00'));
    }

    public function test_several_pickups_in_one_run_and_one_that_fails_is_tried_again(): void
    {
        $this->began();
        foreach (['2027-03-02', '2027-03-03'] as $day) {
            $this->notices("{$day} 18:00", 5);
            $this->scans("{$day} 22:00", 3);
            $this->receipt("{$day} 22:05", 5);
        }
        $fake = Mail::getFacadeRoot();
        Mail::swap($broken = \Mockery::mock());
        $broken->shouldReceive('to')->twice()->andThrow(new \RuntimeException('smtp down'));
        Carbon::setTestNow('2027-03-03 23:00');
        $this->artisan('boxly:mailbox-alerts')->assertFailed()->run();
        $this->assertSame(2, MailboxAlert::where('status', 'failed')->count());

        Mail::swap($fake);
        $this->assertCount(2, $this->at('2027-03-03 23:10'));
        $this->assertSame([2, 2], MailboxAlert::where('status', 'sent')->pluck('attempts')->all());
        $this->assertSame([], $this->at('2027-03-03 23:20'));
    }

    public function test_an_overlapping_run_does_not_send_it_again_and_a_run_cut_off_is_taken_over(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 5);
        $this->scans('2027-03-02 22:00', 3);
        $p = $this->receipt('2027-03-02 22:05', 5);
        MailboxAlert::create(['event_key' => "pickup:p{$p->id}", 'kind' => 'pickup', 'status' => 'sending', 'attempts' => 1, 'claimed_at' => '2027-03-02 23:00']);
        $this->assertSame([], $this->at('2027-03-02 23:01'), 'the other run has it');
        $this->assertCount(1, $this->at('2027-03-03 00:01'));
        // two runs that read the same state: the second one finds it taken
        $claim = new \ReflectionMethod(MailboxAlerts::class, 'claim');
        $e = ['key' => 'pickup:p999', 'kind' => 'pickup', 'refs' => null, 'alert' => ['subject' => 'x']];
        $this->assertSame([true, false], [$claim->invoke(app(MailboxAlerts::class), $e), $claim->invoke(app(MailboxAlerts::class), $e)]);
    }

    // ---- the first run -----------------------------------------------------------------------

    public function test_the_first_run_only_remembers_with_the_old_receipts_there_before_or_right_after(): void
    {
        foreach (['before', 'after'] as $when) {
            foreach ([MailboxAlert::class, MailboxPickup::class, MailboxNotice::class, LabelScan::class] as $m) $m::query()->delete();
            foreach (range(1, 18) as $i) { // every day until an hour ago, two packages short; one was never scanned
                $day = Carbon::parse('2027-03-20 19:00')->subDays(18 - $i);
                $this->notices($day->copy()->subHours(3), 5);
                if ($i !== 17) $this->scans($day, 3);
            }
            $backfill = function () {
                foreach (range(1, 18) as $i) $this->receipt(Carbon::parse('2027-03-20 19:05')->subDays(18 - $i), 5);
            };
            if ($when === 'before') $backfill();
            $this->assertSame([], $this->at('2027-03-20 20:00'), $when);
            if ($when === 'after') $backfill();
            foreach (['2027-03-20 20:10', '2027-03-21 19:10', '2027-03-21 20:10', '2027-03-22 20:00'] as $t) $this->assertSame([], $this->at($t), "{$when} {$t}");

            $this->notices('2027-03-22 17:00', 5);
            $this->scans('2027-03-22 19:00', 4);
            $this->receipt('2027-03-22 19:05', 5);
            $this->assertCount(1, $this->at('2027-03-22 20:10'), "{$when}: a new one is told");
        }
    }

    public function test_an_old_pickup_is_never_told(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 5);
        $this->scans('2027-03-02 22:00', 3);
        $this->receipt('2027-03-02 22:05', 5);
        $this->notices('2027-03-05 18:00', 1);
        $this->assertSame([], $this->at('2027-03-05 22:10'));
    }

    public function test_a_dry_run_prints_and_stores_nothing(): void
    {
        $this->artisan('boxly:mailbox-alerts --dry-run')->expectsOutputToContain('first run')->assertSuccessful()->run();
        $this->assertSame(0, MailboxAlert::count());
        $this->began();
        $rows = MailboxAlert::count();
        $this->notices('2027-03-02 18:00', 5);
        $this->scans('2027-03-02 22:00', 3);
        $this->receipt('2027-03-02 22:05', 5);
        Carbon::setTestNow('2027-03-02 23:00');
        $this->artisan('boxly:mailbox-alerts --dry-run')->expectsOutputToContain('Faltan 2 paquetes de la recolección del 2 mar')->assertSuccessful()->run();
        $this->assertSame($rows, MailboxAlert::count());
        $this->assertCount(1, $this->at('2027-03-02 23:00'), 'and it is still told by the real run');
    }

    // ---- silence -----------------------------------------------------------------------------

    private function covered(string $at): void
    {
        $this->receipt($at, 2);
        $this->scans($at, 2);
    }

    public function test_no_notice_in_three_working_days(): void
    {
        $silent = 'Dejaron de llegar los avisos del buzón';
        $this->began();
        // Thursday 3 p.m.: Friday, Saturday, (Sunday does not count) Monday 3 p.m.
        $this->notices('2027-03-04 22:58', 2);
        $this->covered('2027-03-04 23:30');
        foreach (['2027-03-07 23:30', '2027-03-08 22:50'] as $t) $this->assertSame([], $this->at($t), $t);
        $this->assertSame([$silent], $this->at('2027-03-08 23:10'));
        $this->assertSame([], $this->at('2027-03-09 23:10'), 'one mail per silence');
        // it comes back and stops again, across the change to summer time (Sunday 14): Thursday 3 p.m. to Monday 3 p.m., now 22:00 UTC
        $this->notices('2027-03-11 22:58', 2);
        $this->covered('2027-03-11 23:30');
        $this->assertSame([], $this->at('2027-03-15 21:50'));
        $this->assertSame([$silent], $this->at('2027-03-15 22:10'));
    }

    public function test_a_notice_on_a_sunday_counts_from_monday(): void
    {
        $this->began();
        $this->notices('2027-03-07 20:00', 1); // Sunday noon
        $this->assertSame([], $this->at('2027-03-10 20:30'));
        $this->assertCount(1, $this->at('2027-03-11 08:00')); // the end of Wednesday
    }

    public function test_a_receipt_with_packages_nobody_announced(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 5);
        $this->receipt('2027-03-02 22:05', 5);
        $this->receipt('2027-03-02 22:14', 7); // minutes later: its packages were announced with the others
        $this->scans('2027-03-02 22:00', 12);
        $this->assertSame([], $this->at('2027-03-02 23:00'));
        $this->receipt('2027-03-04 22:05', 6);
        $this->scans('2027-03-04 22:00', 6);
        $this->assertSame(['Dejaron de llegar los avisos del buzón'], $this->at('2027-03-04 23:00'));
        $this->assertSame([], $this->at('2027-03-06 23:00'), 'three working days without one is the same silence');
    }

    public function test_receipts_stopped_only_when_something_waits_for_one(): void
    {
        $this->began();
        foreach (['2027-03-04', '2027-03-06', '2027-03-09'] as $day) $this->notices("{$day} 18:00", 1); // first one waits since the 4th
        $silent = fn (array $subjects) => array_values(array_filter($subjects, fn ($s) => str_contains($s, 'recibos')));
        $this->assertSame([], $silent($this->at('2027-03-11 17:50')));
        $this->assertSame(['Dejaron de llegar los recibos del buzón'], $silent($this->at('2027-03-11 18:10')));
        $this->assertSame([], $silent($this->at('2027-03-12 18:10')));
        // a quiet holiday: a receipt, and then nothing at all for weeks
        $this->covered('2027-03-12 20:00');
        $this->assertSame([], $silent($this->at('2027-03-30 20:00')));
    }

    public function test_scans_without_a_receipt_wait_for_one_too(): void
    {
        $this->began();
        $this->scans('2027-03-02 22:00', 4);
        $this->at('2027-03-03 23:00');
        $this->assertContains('Dejaron de llegar los recibos del buzón', $this->at('2027-03-09 22:10'));
    }

    public function test_a_silence_from_before_the_first_run_is_not_told(): void
    {
        $this->began('2027-03-10 20:00'); // the last notice was on February 27
        $this->assertSame([], $this->at('2027-03-11 20:00'));
        $this->assertSame(['first_run', 'notices_silent'], MailboxAlert::orderBy('id')->pluck('kind')->all());
    }

    public function test_without_an_address_it_does_nothing(): void
    {
        config(['mailbox.alert_email' => '']);
        $this->artisan('boxly:mailbox-alerts')->assertSuccessful()->run();
        $this->assertSame(0, MailboxAlert::count());
    }

    // ---- it got to Tijuana -------------------------------------------------------------------

    public function test_what_got_to_tijuana_is_not_told_as_missing(): void
    {
        $tijuana = fn (string $at, int $n) => LabelScan::create(['location' => 'tijuana', 'tracking_number' => $this->ups($n), 'recipient_name' => 'Somebody Private'])->forceFill(['created_at' => $at])->save();
        $this->began();
        $this->notices('2027-03-02 18:00', 6, true);
        $this->scans('2027-03-02 22:00', 3, true);
        $this->receipt('2027-03-02 22:05', 6);
        $tijuana('2027-03-02 22:40', 4);
        $tijuana('2027-03-02 22:41', 5);
        $this->assertSame(['Falta 1 paquete de la recolección del 2 mar'], $this->at('2027-03-02 23:00'));
        $a = Mail::sent(MailboxAlertMail::class)->last();
        $this->assertSame([$this->ups(6)], $a->alert['missing']);
        $this->assertContains('2 paquetes no se escanearon en San Diego, pero llegaron a Tijuana.', $a->alert['lines']);
        $this->assertStringNotContainsString('Somebody', $a->render());
    }

    public function test_no_mail_when_all_that_is_left_got_to_tijuana(): void
    {
        $this->began();
        $this->notices('2027-03-02 18:00', 3, true);
        $this->receipt('2027-03-02 22:05', 3); // never scanned in San Diego
        foreach ([1, 2, 3] as $n) LabelScan::create(['location' => 'tijuana', 'tracking_number' => $this->ups($n)])->forceFill(['created_at' => '2027-03-03 18:00'])->save();
        $this->assertSame([], $this->at('2027-03-03 22:30'));
        LabelScan::where('location', 'tijuana')->where('tracking_number', $this->ups(3))->delete();
        $this->assertSame(['Falta 1 paquete de la recolección del 2 mar'], $this->at('2027-03-03 22:40'));
    }

    // ---- the reader on WhatsApp Web ----------------------------------------------------------------

    public function test_the_reader_that_stops_is_told_once_and_once_more_when_it_reads_again(): void
    {
        $blank = fn (string $at) => MailboxNotice::create(['source' => 'whatsapp', 'external_id' => uniqid('', true), 'received_at' => $at]);
        $blank('2027-03-01 18:00');
        $this->began();
        $this->assertSame([], $this->at('2027-03-02 17:00'), 'no reader yet: blank is normal');
        Carbon::setTestNow('2027-03-02 17:10');
        \App\Services\MailboxAlerts::readerStarted();
        $a = $blank('2027-03-02 18:00');
        $a->update(['text' => 'Your package is ready for pickup']);
        $b = $blank('2027-03-02 18:20');
        $this->assertSame([], $this->at('2027-03-02 18:40'));
        $this->assertSame(['La computadora dejó de leer los avisos del buzón'], $this->at('2027-03-02 18:51'));
        $c = $blank('2027-03-02 19:00');
        $this->assertSame([], $this->at('2027-03-02 19:40'), 'the same stop');
        foreach ([$b, $c] as $n) $n->update(['text' => 'Your package is ready for pickup']);
        $this->assertSame(['La computadora ya volvió a leer los avisos del buzón'], $this->at('2027-03-02 19:50'));
        $this->assertSame([], $this->at('2027-03-02 20:00'));
        $blank('2027-03-02 21:00');
        $this->assertSame(['La computadora dejó de leer los avisos del buzón'], $this->at('2027-03-02 21:40'), 'another stop');
    }

    public function test_pickups_before_the_clean_start_tell_nobody(): void
    {
        $this->began();
        config(['mailbox.start_at' => '2027-03-05T08:00:00Z']);
        $this->notices('2027-03-03 10:00', 12);
        $this->scans('2027-03-03 20:00', 9);
        $this->receipt('2027-03-03 20:05', 12);
        $this->assertSame([], $this->at('2027-03-03 21:00'));
        config(['mailbox.start_at' => null]);
        $this->assertCount(1, $this->at('2027-03-03 21:10'));
    }
}
