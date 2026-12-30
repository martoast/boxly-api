<?php

namespace Tests\Feature;

use App\Mail\MailboxAlertMail;
use App\Models\LabelScan;
use App\Models\MailboxAlert;
use App\Models\MailboxNotice;
use App\Models\MailboxPickup;
use App\Models\MailboxVisit;
use App\Models\User;
use App\Services\MailboxReconciler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\LiveShoppingTestCase;

/**
 * The guided pickup: /admin|employee/mailbox-check/visits, its labels, and what the check and its alerts make of it. All names and numbers are
 * made up. Times are UTC; San Diego is 8 hours behind.
 *
 *   vendor/bin/phpunit tests/Feature/MailboxVisitsTest.php
 */
class MailboxVisitsTest extends LiveShoppingTestCase
{
    private const URL = '/employee/mailbox-check/visits';
    private User $mau;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'mysql') { // a persistent server: the tables of the test before
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach (['label_scans', 'mailbox_visits', 'mailbox_resolutions', 'mailbox_notices', 'mailbox_pickups', 'mailbox_alerts', 'label_name_aliases', 'personal_access_tokens', 'orders'] as $t) Schema::dropIfExists($t);
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        foreach (['2026_04_29_000007_add_team_to_users', '2026_04_30_000000_create_personal_access_tokens_table', '2026_10_07_000000_create_label_scans_table', '2026_10_09_000000_add_warehouse_locations',
            '2026_11_25_000000_add_customer_match_to_label_scans', '2026_11_25_010000_add_cleared_at_to_label_scans', '2026_12_09_000000_label_match_confidence', '2026_12_13_000000_add_timing_to_label_scans',
            '2026_12_28_000000_create_mailbox_notices_table', '2026_12_28_010000_create_mailbox_pickups_table', '2026_12_28_020000_create_mailbox_resolutions_table',
            '2026_12_29_000000_create_mailbox_alerts_table', '2026_12_29_020000_create_mailbox_visits_table'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}.php", '--force' => true]);
        }
        Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->timestamps(); });
        if (DB::getDriverName() === 'sqlite') DB::statement('PRAGMA ignore_check_constraints = ON'); // the test schema's role column predates 'employee'
        else DB::statement('ALTER TABLE users MODIFY role VARCHAR(20) NOT NULL');
        config(['mailbox.rails' => 'on', 'mailbox.alert_email' => 'team@example.test', 'app.frontend_url' => 'https://app.test']);
        Mail::fake();
        Carbon::setTestNow('2027-03-02 20:00:00');
        $this->mau = $this->employee('Mau Prueba');
        $this->admin = User::factory()->createQuietly(['role' => 'admin', 'name' => 'Admin Prueba']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name, ?string $location = null): User
    {
        return User::factory()->createQuietly(['role' => 'employee', 'team' => 'warehouse', 'warehouse_location' => $location, 'name' => $name]);
    }

    private function customer(string $name, ?string $city = null): User
    {
        return User::factory()->createQuietly(['role' => 'customer', 'name' => $name, 'municipio' => $city, 'phone' => null]);
    }

    private function ups(int $n): string
    {
        return '1ZTEST' . str_pad((string) ($n * 7919), 12, '0', STR_PAD_LEFT);
    }

    private function notices(int $n, string $from = '2027-03-02 17:00', bool $numbers = false): void
    {
        foreach (range(1, $n) as $i) {
            MailboxNotice::create(['source' => 'whatsapp', 'external_id' => uniqid('', true), 'received_at' => Carbon::parse($from)->addMinutes($i), 'tracking_number' => $numbers ? $this->ups($i) : null]);
        }
    }

    private function start(?User $u = null, array $data = [])
    {
        return $this->actingAs($u ?? $this->mau)->postJson(self::URL, $data);
    }

    private function step(int $id, array $data)
    {
        return $this->actingAs($this->mau)->patchJson(self::URL . "/{$id}", $data);
    }

    private function finish(int $id, array $data = [])
    {
        return $this->actingAs($this->mau)->postJson(self::URL . "/{$id}/finish", $data);
    }

    private function scan(?int $visit, array $package, array $extra = [], ?User $u = null)
    {
        $u ??= $this->mau;

        return $this->actingAs($u)->postJson('/' . ($u->isAdmin() ? 'admin' : 'employee') . '/label-scans', ['visit_id' => $visit, 'packages' => [$package + ['recipient_name' => 'Nadie Conocido']]] + $extra);
    }

    /** Scans packages number $from to $to, 20 seconds apart. */
    private function scans(int $visit, int $from, int $to): void
    {
        foreach (range($from, $to) as $i) {
            Carbon::setTestNow(now()->addSeconds(20));
            $this->scan($visit, ['tracking_number' => $this->ups($i)])->assertCreated();
        }
    }

    /** A whole visit up to the camera: $n announced, $counted given. */
    private function ready(int $n, ?int $counted = null, string $answer = 'all', bool $numbers = false): int
    {
        $this->notices($n, '2027-03-02 17:00', $numbers);
        $id = $this->start()->assertCreated()->json('visit.id');
        $this->step($id, ['counted' => $counted ?? $n, 'clerk_answer' => $answer, 'scanning' => true])->assertOk();

        return $id;
    }

    private function receipt(string $at, int $n): void
    {
        $this->actingAs($this->admin)->postJson('/admin/mailbox-check/receipts/ingest', ['receipts' => [['receipt_id' => uniqid(), 'paid_at' => $at, 'package_fee_cents' => $n * 100]]])->assertOk();
    }

    private function alerts(string $at): array
    {
        Carbon::setTestNow($at);
        $before = Mail::sent(MailboxAlertMail::class)->count();
        $this->artisan('boxly:mailbox-alerts')->run();

        return Mail::sent(MailboxAlertMail::class)->slice($before)->map(fn ($m) => $m->alert['subject'])->values()->all();
    }

    private function alertsBegan(): void
    {
        MailboxAlert::create(['event_key' => 'first_run', 'kind' => 'first_run', 'status' => 'seen', 'claimed_at' => '2027-02-01 00:00']);
    }

    // ---- the flow ----------------------------------------------------------------------------

    public function test_a_whole_pickup_and_every_call_repeated(): void
    {
        $this->notices(3);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertOk()
            ->assertExactJson(['enabled' => true, 'visit' => null, 'others' => [], 'waiting' => ['state' => 'some', 'count' => 3, 'numbers' => []]]);

        $id = $this->start()->assertCreated()->assertJsonPath('visit.expected', 3)->assertJsonPath('visit.step', 'count')->assertJsonPath('visit.by', 'Mau Prueba')->json('visit.id');
        $this->start()->assertOk()->assertJsonPath('visit.id', $id);
        $this->start($this->mau, ['alone' => true])->assertOk()->assertJsonPath('visit.id', $id);
        $this->assertSame(1, MailboxVisit::count());

        foreach ([1, 2] as $_) $this->step($id, ['counted' => 2])->assertOk()->assertJsonPath('visit.step', 'ask')->assertJsonPath('visit.target', 2)->assertJsonPath('visit.clerk_answer', null);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit.step', 'ask')->assertJsonPath('visit.counted', 2)->assertJsonPath('waiting.count', 3);
        foreach ([1, 2] as $_) $this->step($id, ['counted' => 3, 'clerk_answer' => 'rest_given', 'scanning' => true])->assertOk()->assertJsonPath('visit.step', 'scan');
        $since = MailboxVisit::find($id)->scanning_at;
        Carbon::setTestNow('2027-03-02 20:05:00');
        // the first answer, arriving late: he is scanning already, nothing changes
        $this->step($id, ['counted' => 2])->assertJsonPath('visit.counted', 3)->assertJsonPath('visit.clerk_answer', 'rest_given')->assertJsonPath('visit.step', 'scan');
        $this->step($id, ['scanning' => true]);
        $this->assertEquals($since, MailboxVisit::find($id)->scanning_at);

        $this->scan($id, ['tracking_number' => $this->ups(1)])->assertCreated()->assertJsonPath('visit', ['id' => $id, 'scanned' => 1, 'added' => 1, 'target' => 3, 'finished' => false]);
        $this->scan($id, ['tracking_number' => $this->ups(1)])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('visit.scanned', 1)->assertJsonPath('visit.added', 0);
        // a reload: same step, same count, and the camera needs no count of what is waiting
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit.scanned', 1)->assertJsonPath('visit.left', 2)->assertJsonPath('visit.step', 'scan')->assertJsonPath('waiting', null);
        $this->scans($id, 2, 3);

        foreach ([1, 2] as $_) {
            $this->finish($id)->assertOk()->assertJsonPath('visit.result', 'complete')->assertJsonPath('visit.left_count', 0)->assertJsonPath('visit.step', 'done')->assertJsonPath('visit.scanned', 3);
            Carbon::setTestNow(now()->addMinute());
        }
        $this->assertSame('2027-03-02 20:05:40', MailboxVisit::find($id)->finished_at->format('Y-m-d H:i:s'));
        $this->step($id, ['counted' => 9])->assertOk()->assertJsonPath('visit.counted', 3);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit', null)->assertJsonPath('waiting.state', 'none');
        $this->assertSame(0, Mail::sent(MailboxAlertMail::class)->count());
    }

    public function test_more_than_announced_and_the_notices_stopped(): void
    {
        $this->notices(2);
        $id = $this->start()->json('visit.id');
        $this->step($id, ['counted' => 5])->assertJsonPath('visit.clerk_answer', 'all')->assertJsonPath('visit.target', 5)->assertJsonPath('visit.step', 'count');
        $this->finish($id);

        Carbon::setTestNow('2027-03-08 20:00:00'); // three working days without a notice
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('waiting', ['state' => 'stopped', 'count' => null, 'numbers' => []]);
        $id = $this->start()->assertJsonPath('visit.expected', null)->assertJsonPath('visit.target', null)->json('visit.id');
        $this->step($id, ['counted' => 4, 'scanning' => true])->assertJsonPath('visit.target', 4)->assertJsonPath('visit.clerk_answer', 'all');
    }

    public function test_the_numbers_to_look_for_only_when_they_are_known(): void
    {
        $this->notices(2, '2027-03-02 17:00', true);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('waiting', ['state' => 'some', 'count' => 2, 'numbers' => [$this->ups(1), $this->ups(2)]]);
        $this->getJson(self::URL . '/current?waiting=0')->assertJsonPath('waiting', null);
    }

    public function test_started_by_mistake_leaves_nothing_behind(): void
    {
        $this->alertsBegan();
        $this->notices(12);
        $id = $this->start()->json('visit.id');
        $this->finish($id)->assertJsonPath('visit.left_count', null)->assertJsonPath('visit.result', 'left');
        $this->assertSame(0, Mail::sent(MailboxAlertMail::class)->count());
        $this->start()->assertCreated()->assertJsonPath('visit.expected', 12);
    }

    public function test_two_people(): void
    {
        $this->notices(4);
        $luz = $this->employee('Luz Prueba');
        $id = $this->start()->json('visit.id');
        $this->start($luz)->assertStatus(409)->assertJsonPath('others.0.id', $id)->assertJsonPath('others.0.by', 'Mau Prueba');
        $this->assertSame(1, MailboxVisit::count());
        $this->actingAs($luz)->patchJson(self::URL . "/{$id}", ['counted' => 1])->assertForbidden();
        $this->postJson(self::URL . "/{$id}/finish")->assertForbidden();

        foreach ([1, 2] as $_) $this->start($luz, ['join' => $id])->assertOk()->assertJsonPath('visit.id', $id)->assertJsonPath('visit.people', ['Mau Prueba', 'Luz Prueba']);
        $this->step($id, ['counted' => 4, 'scanning' => true]);
        $this->scan($id, ['tracking_number' => $this->ups(1)]);
        $this->scan($id, ['tracking_number' => $this->ups(2)], [], $luz)->assertJsonPath('visit.scanned', 2);
        $this->scan($id, ['tracking_number' => $this->ups(1)], [], $luz)->assertJsonPath('visit.added', 0);
        $this->actingAs($luz)->getJson(self::URL . '/current')->assertJsonPath('visit.id', $id)->assertJsonPath('visit.scanned', 2)->assertJsonCount(1, 'visit.to_ask')->assertJsonPath('others', []);

        // the admin sees it live, and may do another one alone
        $this->actingAs($this->admin)->getJson('/admin/mailbox-check/visits/current?waiting=0')->assertJsonPath('visit', null)->assertJsonPath('others.0.scanned', 2)->assertJsonMissingPath('others.0.to_ask');
        $alone = $this->start($this->admin, ['alone' => true])->assertCreated()->json('visit.id');
        $this->assertNotSame($id, $alone);
        $this->start($this->admin)->assertOk()->assertJsonPath('visit.id', $alone);

        // one of the two finishes it: it is over for both
        $this->actingAs($luz)->postJson(self::URL . "/{$id}/finish")->assertJsonPath('visit.left_count', 2);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit', null)->assertJsonPath('others.0.id', $alone);
    }

    public function test_left_open_it_closes_itself_after_12_hours(): void
    {
        $this->alertsBegan();
        $id = $this->ready(5);
        $this->scans($id, 1, 3);
        Carbon::setTestNow('2027-03-03 07:59:00');
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit.scanned', 3);
        $this->assertSame([], $this->alerts('2027-03-03 07:59:30'), 'he may still come back');
        $this->assertSame(['Faltan 2 paquetes de la recolección del 2 mar'], $this->alerts('2027-03-03 08:00:00'));
        $this->assertStringContainsString('se cerró sola', implode(' ', Mail::sent(MailboxAlertMail::class)->last()->alert['lines']));
        $v = MailboxVisit::find($id);
        $this->assertSame(['2027-03-03 08:00:00', 'left', 2], [$v->finished_at->format('Y-m-d H:i:s'), $v->result, $v->left_count]);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit', null);
        // the screens close it too, without the command
        $id = $this->start()->assertCreated()->json('visit.id');
        Carbon::setTestNow('2027-03-03 21:00:00');
        $this->start()->assertCreated();
        $this->assertNotNull(MailboxVisit::find($id)->finished_at);
    }

    // ---- who, and the switch -----------------------------------------------------------------

    public function test_the_switch_and_who(): void
    {
        $this->assertSame('admins', (require config_path('mailbox.php'))['rails'], 'released to the admins first, without an environment variable');
        config(['mailbox.rails' => '']);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('enabled', false);
        $this->start()->assertForbidden();
        config(['mailbox.rails' => 'admins']);
        $this->start()->assertForbidden();
        $this->actingAs($this->admin)->getJson('/admin/mailbox-check/visits/current')->assertJsonPath('enabled', true);
        config(['mailbox.rails' => true]);
        $id = $this->start()->assertCreated()->json('visit.id');
        config(['mailbox.rails' => null]); // turned off half way: he can still finish
        $this->start()->assertOk();
        $this->step($id, ['counted' => 0])->assertOk();
        $this->finish($id)->assertOk();

        config(['mailbox.rails' => 'on']);
        $this->start($this->employee('Tere Prueba', 'tijuana'))->assertForbidden();
        $this->start($this->customer('Ana Ejemplo'))->assertForbidden();
        $this->step($id, ['counted' => -1])->assertStatus(422);
        $this->step($id, ['clerk_answer' => 'maybe'])->assertStatus(422);
        $this->step(999, ['counted' => 1])->assertNotFound();
    }

    public function test_before_its_migration_everything_works_as_today(): void
    {
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_29_020000_create_mailbox_visits_table.php', '--force' => true]);
        $this->assertFalse(Schema::hasTable('mailbox_visits'));
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertOk()->assertJsonPath('enabled', false);
        $this->start()->assertStatus(503);
        $this->scan(5, ['tracking_number' => $this->ups(1)], ['scan_key' => 'k'])->assertCreated()->assertJsonPath('visit', null);
        $this->actingAs($this->admin)->getJson('/admin/mailbox-check')->assertOk()->assertJsonPath('chapters.0.visits', []);
        $this->receipt('2027-03-02 20:00:00', 1);
        $this->artisan('boxly:mailbox-alerts')->assertSuccessful();
    }

    // ---- its labels --------------------------------------------------------------------------

    public function test_a_label_sent_again_without_an_answer_is_one_package(): void
    {
        $id = $this->ready(3);
        // no number to recognise it by: only the phone's own key says it is the same upload
        $first = $this->scan($id, ['tracking_number' => null, 'needs_check' => true], ['scan_key' => 'phone-1'])->assertCreated()->assertJsonPath('visit.scanned', 1);
        $again = $this->scan($id, ['tracking_number' => null, 'needs_check' => true], ['scan_key' => 'phone-1'])->assertOk()->assertJsonPath('visit.scanned', 1)->assertJsonPath('visit.added', 1)->assertJsonMissingPath('duplicate');
        $this->assertSame($first->json('data.0.id'), $again->json('data.0.id'));
        $this->scan($id, ['tracking_number' => $this->ups(1)], ['scan_key' => 'phone-2'])->assertCreated();
        $this->scan($id, ['tracking_number' => $this->ups(1)], ['scan_key' => 'phone-2'])->assertOk()->assertJsonMissingPath('data.0.duplicate');
        $this->scan($id, ['tracking_number' => $this->ups(1)], ['scan_key' => 'phone-3'])->assertJsonPath('data.0.duplicate', true)->assertJsonPath('visit.scanned', 2);
        $this->assertSame(2, LabelScan::count());
    }

    public function test_the_other_number_of_the_same_box_is_not_one_more(): void
    {
        $id = $this->ready(3);
        $usps = '9400100000000000000004';
        $this->scan($id, ['tracking_number' => $this->ups(1), 'other_tracking' => ["usps:{$usps}"], 'barcodes' => [$this->ups(1), $usps]])->assertJsonPath('visit.added', 1);
        $this->scan($id, ['tracking_number' => $usps, 'barcodes' => [$usps]])->assertCreated()->assertJsonPath('visit.scanned', 1)->assertJsonPath('visit.added', 0);
        $this->finish($id)->assertJsonPath('visit.left_count', 2);
    }

    public function test_which_visit_a_label_can_be_of(): void
    {
        $before = $this->scan(null, ['tracking_number' => $this->ups(1)])->assertJsonMissingPath('visit')->json('data.0.id'); // a minute before he tapped Start
        $old = $this->scan(null, ['tracking_number' => $this->ups(2)])->json('data.0.id');
        LabelScan::whereKey($old)->update(['created_at' => '2027-03-01 10:00:00']);
        $id = $this->ready(4);
        $this->scan($id, ['tracking_number' => $this->ups(1)])->assertOk()->assertJsonMissingPath('data.0.duplicate')->assertJsonPath('data.0.id', $before)->assertJsonPath('visit.scanned', 1)->assertJsonPath('visit.added', 1);
        $this->scan($id, ['tracking_number' => $this->ups(2)])->assertJsonPath('duplicate', true)->assertJsonPath('visit.scanned', 1);
        // an admin does not say where: the PO box is San Diego's. Anybody else's visit, or none: saved all the same
        $this->scan($id, ['tracking_number' => $this->ups(3)], [], $this->admin)->assertJsonPath('data.0.location', 'san_diego')->assertJsonPath('visit.scanned', 2);
        $tere = $this->employee('Tere Prueba', 'tijuana');
        $this->scan($id, ['tracking_number' => $this->ups(3)], [], $tere)->assertCreated()->assertJsonPath('data.0.location', 'tijuana')->assertJsonPath('visit', null);
        $this->scan(999, ['tracking_number' => $this->ups(4)])->assertCreated()->assertJsonPath('visit', null);
        Carbon::setTestNow('2027-03-03 20:00:01'); // a day after it began
        $this->scan($id, ['tracking_number' => $this->ups(5)])->assertCreated()->assertJsonPath('visit', null);
        // moved to the other warehouse by an admin: not one of his
        $this->actingAs($this->admin)->putJson("/admin/label-scans/{$before}", ['location' => 'tijuana'])->assertOk();
        $this->assertSame(1, (new \App\Services\MailboxVisits())->scanned(MailboxVisit::find($id)));
    }

    public function test_labels_without_signal_are_not_missing_and_one_found_later_is_no_longer_left(): void
    {
        $this->alertsBegan();
        $id = $this->ready(5);
        $this->scans($id, 1, 2);
        $this->finish($id, ['pending' => 2])->assertJsonPath('visit.left_count', 1);
        $this->assertSame(0, Mail::sent(MailboxAlertMail::class)->count(), 'two are still on the phone: no figures yet');
        $this->scans($id, 3, 4);
        $this->assertSame(1, MailboxVisit::find($id)->left_count);
        $this->assertSame(['Falta 1 paquete de la recolección del 2 mar'], $this->alerts('2027-03-02 20:05:00'));
        $this->scan($id, ['tracking_number' => $this->ups(5)])->assertJsonPath('visit.finished', true)->assertJsonPath('visit.scanned', 5);
        $this->assertSame([0, 'complete'], [MailboxVisit::find($id)->left_count, MailboxVisit::find($id)->result]);
        // the answers may come with the end, when the step before never arrived
        $id = $this->start()->json('visit.id');
        $this->finish($id, ['counted' => 1, 'clerk_answer' => 'all'])->assertJsonPath('visit.counted', 1)->assertJsonPath('visit.left_count', 1);
    }

    // ---- whose is it -------------------------------------------------------------------------

    public function test_the_likely_customers_come_with_the_match_and_with_the_label(): void
    {
        $a = $this->customer('Karla Modelo', 'Villa Prueba');
        $b = $this->customer('Karla Muestrario', 'Puerto Ejemplo');
        $sure = $this->customer('Ana Lucia Ejemplo', 'Ciudad Demo');
        foreach (['Karla Moderna', 'Karla Monterrubio', 'Pedro Inventado'] as $n) $this->customer($n);

        $lines = fn (string $t) => [['name' => $t, 'name_lines' => [['text' => $t, 'source' => 'to_anchor']]]];
        $r = $this->actingAs($this->mau)->postJson('/employee/label-scans/match-text', ['passes' => $lines('Karla Mo')])->assertOk()->json('data');
        $this->assertNotSame('matched', $r['status']);
        $this->assertCount(3, $r['likely']);
        $this->assertContains(['id' => $a->id, 'name' => 'Karla Modelo', 'city' => 'Villa Prueba'], $r['likely']);
        $this->postJson('/employee/label-scans/match-text', ['passes' => $lines('ANA LUCIA EJEMPLO')])
            ->assertJsonPath('data.customer', ['id' => $sure->id, 'name' => 'Ana Lucia Ejemplo', 'city' => 'Ciudad Demo'])->assertJsonPath('data.likely', []);

        $id = $this->ready(3);
        $s = $this->scan($id, ['tracking_number' => $this->ups(1), 'recipient_name' => null, 'passes' => $lines('Karla M')])->assertCreated();
        $this->assertContains(['id' => $b->id, 'name' => 'Karla Muestrario', 'city' => 'Puerto Ejemplo'], $s->json('data.0.candidates'));
        $this->assertLessThanOrEqual(3, count($s->json('data.0.candidates')));
        $this->scan($id, ['tracking_number' => $this->ups(2), 'recipient_name' => null, 'passes' => $lines('ANA LUCIA EJEMPLO')])->assertJsonPath('data.0.user_id', $sure->id)->assertJsonMissingPath('data.0.candidates');
        $this->scan(null, ['tracking_number' => $this->ups(9), 'recipient_name' => 'Karla Muestra'])->assertJsonMissingPath('data.0.candidates'); // today's screen

        // the phone went dark with the question open: it is asked again, until he answers or says he does not know
        $ask = $this->getJson(self::URL . '/current')->assertJsonCount(1, 'visit.to_ask')->json('visit.to_ask.0');
        $this->assertSame([$s->json('data.0.id'), 'Karla M'], [$ask['id'], $ask['recipient_name']]);
        $this->assertContains($b->id, array_column($ask['candidates'], 'id'));
        $this->putJson("/employee/label-scans/{$ask['id']}", ['needs_check' => true])->assertOk();
        $this->getJson(self::URL . '/current')->assertJsonPath('visit.to_ask', []);
        $this->actingAs($this->admin)->getJson('/admin/label-scans?needs_check=1&location=san_diego')->assertJsonPath('data.data.0.id', $ask['id']);
    }

    public function test_the_customer_list_for_the_phone(): void
    {
        $a = $this->customer('Zoé Muñiz Prueba', 'Ciudad Demo');
        $b = $this->customer('Ana Ejemplo');
        $b->forceFill(['estado' => 'Estado Demo'])->saveQuietly();
        $r = $this->actingAs($this->mau)->getJson('/employee/label-scans/customers')->assertOk()->assertExactJson(['success' => true, 'data' => [[$b->id, 'Ana Ejemplo', 'Estado Demo'], [$a->id, 'Zoé Muñiz Prueba', 'Ciudad Demo']]]);
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->actingAs($this->admin)->getJson('/admin/label-scans/customers')->assertOk();
        $this->actingAs($a)->getJson('/employee/label-scans/customers')->assertForbidden();
        $this->getJson('/admin/label-scans/customers')->assertForbidden();
        app('auth')->forgetGuards();
        $this->getJson('/employee/label-scans/customers')->assertUnauthorized();
    }

    public function test_the_customer_list_is_small_and_fast(): void
    {
        $names = ['María', 'José', 'Guadalupe', 'Fernanda', 'Alejandro', 'Verónica', 'Ximena', 'Rodrigo', 'Daniela', 'Héctor'];
        $last = ['Ejemplo', 'Muestrario', 'Demostración', 'Prueba', 'Ficticio', 'Modelo', 'Inventado', 'Supuesto', 'Ensayo', 'Maqueta'];
        $rows = [];
        for ($i = 0; $i < 2500; $i++) {
            $rows[] = ['name' => $names[$i % 10] . ' ' . $names[intdiv($i, 7) % 10] . ' ' . $last[intdiv($i, 10) % 10] . ' ' . $last[($i * 7) % 10] . chr(97 + $i % 26), 'email' => "c{$i}@example.test", 'password' => 'x', 'role' => 'customer', 'municipio' => 'Ciudad Demo ' . ($i * 13 % 300)];
        }
        foreach (array_chunk($rows, 500) as $chunk) DB::table('users')->insert($chunk);
        $this->actingAs($this->mau)->getJson('/employee/label-scans/customers')->assertOk();
        DB::enableQueryLog();
        $t = microtime(true);
        $r = $this->getJson('/employee/label-scans/customers')->assertOk();
        $ms = (microtime(true) - $t) * 1000;
        $this->assertCount(1, DB::getQueryLog());
        $this->assertCount(2500, $r->json('data'));
        $bytes = strlen($r->getContent());
        fwrite(STDERR, sprintf("\n[visits] 2500 customers on %s: %.1f KB, %.1f KB gzipped, %.0f ms\n", DB::getDriverName(), $bytes / 1024, strlen(gzencode($r->getContent(), 6)) / 1024, $ms));
        $this->assertLessThan(200 * 1024, $bytes);
        $this->assertLessThan(500, $ms);

        $match = ['passes' => [['name_lines' => [['text' => 'Maria Fernanda Ejempl', 'source' => 'to_anchor']]]]];
        $this->postJson('/employee/label-scans/match-text', $match)->assertOk();
        $t = microtime(true);
        $this->assertCount(3, $this->postJson('/employee/label-scans/match-text', $match)->assertOk()->json('data.likely'));
        fwrite(STDERR, sprintf("[visits] match with its likely customers, 2500 customers: %.0f ms\n", (microtime(true) - $t) * 1000));
    }

    // ---- what the check makes of it ----------------------------------------------------------

    public function test_a_finished_pickup_is_judged_at_once_and_an_open_one_is_not(): void
    {
        $id = $this->ready(3, null, 'all', true);
        $this->receipt('2027-03-02 20:01:00', 3);
        $this->assertSame(MailboxPickup::first()->id, MailboxVisit::find($id)->pickup_id);
        $this->scans($id, 1, 3);
        $chapter = fn () => $this->actingAs($this->admin)->getJson('/admin/mailbox-check')->assertOk()->assertJsonCount(1, 'chapters')->json('chapters.0');
        Carbon::setTestNow('2027-03-02 21:30:00'); // a long pause, and it is still open
        $this->assertSame(['to_scan', 'pending'], [$chapter()['state'], $chapter()['level']]);
        $this->getJson('/admin/mailbox-check/visits/current')->assertJsonPath('others.0.paid.count', 3)->assertJsonPath('others.0.paid.amount_cents', 300)->assertJsonPath('others.0.paid.at', '2027-03-02T20:01:00Z');
        $this->finish($id);
        $c = $chapter();
        $this->assertSame(['closed', 'ok'], [$c['state'], $c['level']]);
        $this->assertSame([$id, 'Mau Prueba', 3, 3, 'all', 'complete', 0, 3, true], array_map(fn ($k) => $c['visits'][0][$k], ['id', 'by', 'expected', 'counted', 'clerk_answer', 'result', 'left_count', 'scanned', 'over']));
        $this->getJson("/admin/mailbox-check/{$c['key']}")->assertJsonPath('chapter.visits.0.id', $id);
    }

    public function test_what_he_cannot_find_is_told_at_once_and_only_once(): void
    {
        $this->alertsBegan();
        $id = $this->ready(5, null, 'all', true);
        $this->scans($id, 1, 3);
        $this->finish($id)->assertJsonPath('visit.left_count', 2);
        $mail = Mail::sent(MailboxAlertMail::class);
        $this->assertCount(1, $mail);
        $a = $mail->first()->alert;
        $this->assertSame('Faltan 2 paquetes de la recolección del 2 mar', $a['subject']);
        $this->assertSame([$this->ups(4), $this->ups(5)], $a['missing']);
        $this->assertContains('Mau contó 5 paquetes y escaneó 3. Dijo que no encuentra los demás.', $a['lines']);
        $this->assertStringContainsString('Mau contó', $mail->first()->render());

        $this->finish($id);
        $this->receipt('2027-03-02 20:00:30', 5); // it comes after
        foreach (['2027-03-02 20:30', '2027-03-02 22:00', '2027-03-04 22:00'] as $at) $this->assertSame([], $this->alerts($at), $at);
        $this->assertCount(1, Mail::sent(MailboxAlertMail::class));
    }

    public function test_none_of_them_scanned_and_the_receipt_later_is_one_mail(): void
    {
        $this->alertsBegan();
        $id = $this->ready(4, 3, 'not_there');
        $this->finish($id);
        $a = Mail::sent(MailboxAlertMail::class)->sole()->alert;
        $this->assertSame('Faltan 3 paquetes de la recolección del 2 mar', $a['subject']);
        $this->assertSame(['El buzón había avisado de 4 y le dio 3 a Mau: en el mostrador dijeron que no tienen los demás.', 'Mau contó 3 paquetes y escaneó 0. Dijo que no encuentra los demás.'], $a['lines']);
        $this->receipt('2027-03-02 20:00:00', 3);
        $this->assertSame([], $this->alerts('2027-03-02 21:00'));
        $this->assertSame([], $this->alerts('2027-03-04 10:00'));
    }

    public function test_a_pickup_before_the_clean_start_tells_nobody(): void
    {
        $this->alertsBegan();
        config(['mailbox.start_at' => '2027-03-05T08:00:00Z']);
        $this->finish($this->ready(4, 3, 'not_there'));
        $this->assertSame([], $this->alerts('2027-03-02 21:00'));
        $this->assertCount(0, Mail::sent(MailboxAlertMail::class));
        config(['mailbox.start_at' => '2027-03-02T08:00:00Z']);
        $this->assertSame(['Faltan 3 paquetes de la recolección del 2 mar'], $this->alerts('2027-03-02 21:10'));
    }

    /** While the pickup was open its labels were scanned with the everyday scanner (they carry no visit): nothing is missing. */
    public function test_scanned_with_the_everyday_scanner_is_not_missing(): void
    {
        foreach ([true, false] as $receipt) {
            MailboxAlert::query()->delete();
            $this->alertsBegan();
            Carbon::setTestNow($receipt ? '2027-03-02 20:00:00' : '2027-03-09 20:00:00');
            $this->notices(3, now()->subHours(3)->format('Y-m-d H:i'));
            $id = $this->start()->assertCreated()->json('visit.id');
            $this->step($id, ['counted' => 3, 'clerk_answer' => 'all', 'scanning' => true]);
            if ($receipt) $this->receipt('2027-03-02 20:01:00', 3);
            foreach ([1, 2, 3] as $i) {
                Carbon::setTestNow(now()->addMinute());
                $this->scan(null, ['tracking_number' => $this->ups($i + ($receipt ? 0 : 50))], ['location' => 'san_diego'], $i === 3 ? $this->admin : null)->assertCreated();
            }
            // the admin sees them as they come; the phone keeps to what it scanned
            $this->actingAs($this->admin)->getJson('/admin/mailbox-check/visits/current')->assertJsonPath('others.0.scanned', 3);
            $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit.scanned', 0);
            $this->assertSame([], $this->alerts(now()->addHours(12)->addMinute()->format('Y-m-d H:i:s')), $receipt ? 'with its receipt' : 'without it');
            $v = MailboxVisit::find($id);
            $this->assertSame(['complete', 0, 3], [$v->result, $v->left_count, LabelScan::where('visit_id', $id)->count()]);
        }
        // one of three really is missing: still told
        MailboxAlert::query()->delete();
        $this->alertsBegan();
        Carbon::setTestNow('2027-03-16 20:00:00');
        $this->notices(3, '2027-03-16 17:00');
        $id = $this->start()->json('visit.id');
        $this->step($id, ['counted' => 3, 'scanning' => true]);
        foreach ([71, 72] as $i) $this->scan(null, ['tracking_number' => $this->ups($i)]);
        $this->assertContains('Falta 1 paquete de la recolección del 16 mar', $this->alerts('2027-03-17 08:01:00'));
    }

    public function test_nobody_finished_it_and_all_of_it_was_scanned_before_he_started(): void
    {
        $this->alertsBegan();
        foreach ([1, 2, 3] as $i) $this->scan(null, ['tracking_number' => $this->ups($i)]);
        Carbon::setTestNow('2027-03-02 20:10:00');
        $id = $this->ready(3);
        $this->receipt('2027-03-02 20:10:00', 3);
        $this->assertSame([], $this->alerts('2027-03-03 08:11:00'));
        $this->assertSame(3, MailboxVisit::find($id)->left_count);
        // but when he says himself that he cannot find them, he is believed
        Carbon::setTestNow('2027-03-09 20:00:00');
        foreach ([21, 22] as $i) $this->scan(null, ['tracking_number' => $this->ups($i)]);
        Carbon::setTestNow('2027-03-09 20:10:00');
        $this->notices(2, '2027-03-09 17:00');
        $id = $this->start()->json('visit.id');
        $this->step($id, ['counted' => 2, 'scanning' => true]);
        $this->finish($id);
        $this->assertSame('Faltan 2 paquetes de la recolección del 9 mar', Mail::sent(MailboxAlertMail::class)->sole()->alert['subject']);
    }

    public function test_two_pickups_at_once_take_only_their_own_peoples_labels(): void
    {
        $this->alertsBegan();
        $id = $this->ready(2);
        $other = $this->start($this->admin, ['alone' => true])->assertCreated()->json('visit.id');
        $this->actingAs($this->admin)->patchJson("/admin/mailbox-check/visits/{$other}", ['counted' => 1, 'clerk_answer' => 'not_there', 'scanning' => true])->assertOk();
        Carbon::setTestNow('2027-03-02 20:05:00');
        $this->scan(null, ['tracking_number' => $this->ups(1)]);
        $this->scan(null, ['tracking_number' => $this->ups(2)], ['location' => 'san_diego'], $this->admin);
        $this->finish($id)->assertJsonPath('visit.scanned', 1)->assertJsonPath('visit.left_count', 1);
        $this->assertSame([1, null], [LabelScan::where('visit_id', $id)->count(), LabelScan::where('created_by', $this->admin->id)->value('visit_id')]);
    }

    /** "The team knows 12 are missing" on the phone and the mail go together. */
    public function test_the_counter_gave_him_none_is_told(): void
    {
        foreach ([true, false] as $k => $numbers) {
            MailboxAlert::query()->delete();
            MailboxNotice::query()->delete();
            $this->alertsBegan();
            Carbon::setTestNow($numbers ? '2027-03-02 20:00:00' : '2027-03-09 20:00:00');
            $this->notices(12, now()->subHours(3)->format('Y-m-d H:i'), $numbers);
            $id = $this->start()->json('visit.id');
            $this->step($id, ['counted' => 0, 'clerk_answer' => 'not_there', 'scanning' => true]);
            $this->finish($id)->assertJsonPath('visit.result', 'left')->assertJsonPath('visit.left_count', 0);
            $mail = Mail::sent(MailboxAlertMail::class);
            $this->assertCount($k + 1, $mail);
            $this->assertSame('El buzón no nos dio ninguno de los 12 paquetes avisados (' . ($numbers ? 2 : 9) . ' mar)', $mail->last()->alert['subject']);
            $this->assertSame(['El buzón avisó de 12 paquetes y no le dieron ninguno a Mau: en el mostrador dijeron que no los tienen.'], $mail->last()->alert['lines']);
            $this->assertStringContainsString('ninguno', $mail->last()->render());
            $this->finish($id);
            foreach ([1, 26, 38] as $h) $this->assertSame([], $this->alerts(MailboxVisit::find($id)->finished_at->addHours($h)->format('Y-m-d H:i:s')), "{$h} h later");
        }
    }

    /** 12 announced, 9 given, "they don't have them": the team knows it at once and once, with numbers in the notices or without them. */
    public function test_the_counter_gave_him_fewer_is_told_once(): void
    {
        foreach ([true, false] as $k => $numbers) {
            MailboxAlert::query()->delete();
            MailboxNotice::query()->delete();
            $this->alertsBegan();
            Carbon::setTestNow($numbers ? '2027-03-02 20:00:00' : '2027-03-09 20:00:00');
            $this->notices(12, now()->subHours(3)->format('Y-m-d H:i'), $numbers);
            $id = $this->start()->json('visit.id');
            $this->step($id, ['counted' => 9, 'clerk_answer' => 'not_there', 'scanning' => true]);
            foreach (range(1, 9) as $i) $this->scan($id, ['tracking_number' => $this->ups($i + 50 * $k)])->assertCreated();
            $this->finish($id)->assertJsonPath('visit.result', 'complete')->assertJsonPath('visit.left_count', 0);
            $mail = Mail::sent(MailboxAlertMail::class);
            $this->assertCount($k + 1, $mail);
            $a = $mail->last()->alert;
            $this->assertSame('El buzón no nos dio 3 de los 12 paquetes avisados (' . ($numbers ? 2 : 9) . ' mar)', $a['subject']);
            $this->assertContains('El buzón había avisado de 12 y le dio 9 a Mau: en el mostrador dijeron que no tienen los demás.', $a['lines']);
            $this->assertSame($numbers ? [$this->ups(10), $this->ups(11), $this->ups(12)] : [], $a['missing']);
            $mail->last()->render();
            $this->finish($id);
            $this->receipt(now()->addMinute()->format('Y-m-d H:i:s'), 9); // it comes after, and adds up
            foreach ([1, 26, 38] as $h) $this->assertSame([], $this->alerts(MailboxVisit::find($id)->finished_at->addHours($h)->format('Y-m-d H:i:s')), "{$h} h later");
        }

        // they gave him the rest, or the team does not want it: nothing
        foreach ([['rest_given', true], ['not_there', false]] as $k => [$answer, $on]) {
            config(['mailbox.tell_fewer' => $on]);
            Carbon::setTestNow('2027-03-' . (16 + 7 * $k) . ' 20:00:00');
            MailboxNotice::query()->delete();
            $this->notices(3, now()->subHours(3)->format('Y-m-d H:i'));
            $id = $this->start()->json('visit.id');
            $this->step($id, ['counted' => $answer === 'not_there' ? 2 : 3, 'clerk_answer' => $answer, 'scanning' => true]);
            foreach (range(1, $answer === 'not_there' ? 2 : 3) as $i) $this->scan($id, ['tracking_number' => $this->ups($i + 200 + 50 * $k)]);
            $this->finish($id);
            $this->assertCount(2, Mail::sent(MailboxAlertMail::class), $answer);
        }
    }

    public function test_he_goes_back_and_corrects_the_number_or_has_one_more(): void
    {
        $id = $this->ready(12); // "Yes, I have 12", by mistake: he was scanning already
        $this->step($id, ['counted' => 9, 'clerk_answer' => 'not_there', 'scanning' => true])->assertJsonPath('visit.counted', 12);
        $this->step($id, ['counted' => 9, 'clerk_answer' => 'not_there', 'scanning' => true, 'recount' => true])->assertJsonPath('visit.counted', 9)->assertJsonPath('visit.clerk_answer', 'not_there');
        $this->scans($id, 1, 9);
        $this->finish($id, ['counted' => 10, 'clerk_answer' => 'not_there', 'recount' => true])->assertJsonPath('visit.left_count', 1);
        $this->step($id, ['counted' => 3, 'recount' => true])->assertJsonPath('visit.counted', 10);
    }

    public function test_not_now_leaves_nothing_behind(): void
    {
        $this->alertsBegan();
        $id = $this->ready(12);
        $this->finish($id, ['cancel' => true])->assertJsonPath('visit.step', 'done')->assertJsonPath('visit.counted', null)->assertJsonPath('visit.left_count', null);
        $this->finish($id, ['cancel' => true])->assertOk();
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit', null)->assertJsonPath('waiting.count', 12);
        $this->assertSame([], $this->alerts('2027-03-02 21:00'));

        // with a label in it, it is a real one; with somebody else in it, only he leaves
        $id = $this->start()->assertCreated()->json('visit.id');
        $luz = $this->employee('Luz Prueba');
        $this->start($luz, ['join' => $id]);
        $this->finish($id, ['cancel' => true])->assertJsonPath('visit.people', ['Luz Prueba'])->assertJsonPath('visit.finished_at', null);
        $this->start($this->mau, ['join' => $id]);
        $this->step($id, ['counted' => 3, 'scanning' => true]);
        $this->scan($id, ['tracking_number' => $this->ups(1)]);
        $this->finish($id, ['cancel' => true])->assertJsonPath('visit.finished_at', null)->assertJsonPath('visit.counted', 3)->assertJsonCount(2, 'visit.people');
    }

    /** One of the two taps "I can't find them" while the other phone still holds labels without a signal. */
    public function test_two_people_and_some_left_waits_half_an_hour(): void
    {
        $this->alertsBegan();
        $luz = $this->employee('Luz Prueba');
        $id = $this->ready(5);
        $this->start($luz, ['join' => $id]);
        $this->receipt('2027-03-02 20:00:10', 5);
        $this->scans($id, 1, 3);
        $this->finish($id)->assertJsonPath('visit.left_count', 2);
        $this->assertSame([], $this->alerts('2027-03-02 20:12:00'));
        $this->assertCount(0, Mail::sent(MailboxAlertMail::class));
        foreach ([4, 5] as $i) $this->scan($id, ['tracking_number' => $this->ups($i)], [], $luz)->assertCreated();
        $this->assertSame([0, 'complete'], [MailboxVisit::find($id)->left_count, MailboxVisit::find($id)->result]);
        $this->assertSame([], $this->alerts('2027-03-02 21:00:00'));

        // nothing came: told, half an hour later
        Carbon::setTestNow('2027-03-09 20:00:00');
        $this->notices(3, '2027-03-09 17:00');
        $id = $this->start()->json('visit.id');
        $this->start($luz, ['join' => $id]);
        $this->step($id, ['counted' => 3, 'scanning' => true]);
        $this->scans($id, 31, 32);
        $this->finish($id);
        $this->assertSame([], $this->alerts('2027-03-09 20:30:00'));
        $this->assertSame(['Falta 1 paquete de la recolección del 9 mar'], $this->alerts('2027-03-09 20:31:00'));
    }

    public function test_a_choice_taken_back_is_not_remembered(): void
    {
        [$a, $b] = [$this->customer('Karla Modelo'), $this->customer('Karla Muestrario')];
        $id = $this->ready(3);
        $scan = $this->scan($id, ['tracking_number' => null, 'recipient_name' => 'KARLA DEMO M'])->json('data.0.id');
        $put = fn (array $d) => $this->actingAs($this->mau)->putJson("/employee/label-scans/{$scan}", $d)->assertOk();
        $put(['user_id' => $a->id]);
        $put(['user_id' => $b->id]);
        $this->assertSame([$b->id], DB::table('label_name_aliases')->pluck('user_id')->map(fn ($x) => (int) $x)->all());
        $put(['user_id' => null, 'needs_check' => true]); // "I don't know" after all: the team's list
        $this->assertSame(0, DB::table('label_name_aliases')->count());
        $row = LabelScan::find($scan);
        $this->assertSame([null, true], [$row->user_id, (bool) $row->needs_check]);
        $this->actingAs($this->mau)->getJson(self::URL . '/current')->assertJsonPath('visit.to_ask', []);
        // a photo of nothing: taken again, it was no package
        $this->deleteJson("/employee/label-scans/{$scan}")->assertOk();
        $this->getJson(self::URL . '/current')->assertJsonPath('visit.scanned', 0);
    }

    public function test_another_pickup_of_the_same_day_is_told_on_its_own(): void
    {
        $this->alertsBegan();
        $id = $this->ready(3);
        $this->scans($id, 1, 2);
        $this->receipt('2027-03-02 20:00:10', 3);
        $this->finish($id);
        $this->assertCount(1, Mail::sent(MailboxAlertMail::class));
        Carbon::setTestNow('2027-03-02 21:30:00');
        $this->notices(3, '2027-03-02 21:00');
        $second = $this->start()->assertCreated()->json('visit.id');
        $this->step($second, ['counted' => 3, 'scanning' => true]);
        $this->receipt('2027-03-02 21:31:00', 3);
        $this->scans($second, 11, 12);
        $this->assertSame([], $this->alerts('2027-03-02 22:30'), 'still going');
        $this->finish($second)->assertJsonPath('visit.left_count', 1);
        $this->assertCount(2, Mail::sent(MailboxAlertMail::class));
        $this->assertSame([], $this->alerts('2027-03-03 10:00'));
    }

    public function test_the_first_run_of_the_alerts_is_never_taken_by_a_visit(): void
    {
        $id = $this->ready(3);
        $this->finish($id);
        $this->assertSame([0, 0], [MailboxAlert::count(), Mail::sent(MailboxAlertMail::class)->count()]);
        $this->assertSame([], $this->alerts('2027-03-02 20:10'));
        $this->assertSame([], $this->alerts('2027-03-02 20:20'));
    }

    /** "It needs to be fast": the old matcher reads every customer (0.2 s with 2,500); a label the phone read never needs it. */
    public function test_a_label_the_phone_read_does_not_load_every_customer(): void
    {
        $this->customer('Karla Modelo');
        $visit = $this->start()->json('visit.id');
        $this->scan($visit, ['tracking_number' => $this->ups(90), 'recipient_name' => null, 'passes' => [['name' => null, 'name_lines' => []]]]); // the finder's index is built once
        $all = 0;
        DB::listen(function ($q) use (&$all) { if (preg_match('/^select [`"]id[`"], [`"]name[`"], [`"]phone[`"] from [`"]users[`"]/', $q->sql)) $all++; });
        $r = $this->scan($visit, ['tracking_number' => $this->ups(91), 'recipient_name' => 'KARLA MODELO', 'passes' => [['rotation' => 0, 'name' => 'KARLA MODELO', 'name_lines' => [['text' => 'KARLA MODELO', 'score' => 0.98, 'source' => 'ocr']]]]])->assertCreated();
        $this->assertSame('matched', $r->json('data.0.match_status'));
        $this->assertSame(0, $all);
        $this->scan($visit, ['tracking_number' => $this->ups(92), 'recipient_name' => 'KARLA MODELO'])->assertCreated()->assertJsonPath('data.0.match_status', 'matched'); // no lines: as before
        $this->assertSame(1, $all);
    }
}
