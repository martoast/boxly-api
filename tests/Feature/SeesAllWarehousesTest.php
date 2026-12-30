<?php

namespace Tests\Feature;

use App\Models\LabelScan;
use App\Models\MailboxNotice;
use App\Models\MailboxVisit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\LiveShoppingTestCase;

/**
 * users.sees_all_warehouses: the one employee who oversees both warehouses, and that nothing changed for anybody else. All names and numbers are made up.
 *
 *   vendor/bin/phpunit tests/Feature/SeesAllWarehousesTest.php
 */
class SeesAllWarehousesTest extends LiveShoppingTestCase
{
    private const MARK = 'database/migrations/2026_12_30_000000_add_sees_all_warehouses_to_users.php';
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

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
        Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        if (! Schema::hasTable('affiliates')) Schema::create('affiliates', function ($t) { $t->id(); $t->foreignId('user_id'); $t->timestamps(); }); // /user looks for one
        if (DB::getDriverName() === 'sqlite') DB::statement('PRAGMA ignore_check_constraints = ON'); // the test schema's role column predates 'employee'
        else DB::statement('ALTER TABLE users MODIFY role VARCHAR(20) NOT NULL');
        config(['mailbox.rails' => 'admins', 'mailbox.alert_email' => 'team@example.test']);
        Mail::fake();
        Storage::fake('spaces');
        Carbon::setTestNow('2027-03-02 20:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mark(): void
    {
        $this->artisan('migrate', ['--path' => self::MARK, '--force' => true]);
    }

    private function user(string $name, array $values): User
    {
        $u = User::factory()->createQuietly(['name' => $name] + $values);

        return $u->fresh();
    }

    /** Erick with the mark, set by hand as the migration does. */
    private function erick(): User
    {
        if (! Schema::hasColumn('users', 'sees_all_warehouses')) $this->mark();
        $u = $this->user('Erick Prueba', ['role' => 'employee', 'team' => 'warehouse', 'warehouse_location' => 'tijuana']);
        DB::table('users')->where('id', $u->id)->update(['sees_all_warehouses' => true]);

        return $u->fresh();
    }

    private function everybodyElse(): array
    {
        $w = ['role' => 'employee', 'team' => 'warehouse'];

        return ['mau' => $this->user('Mau Prueba', $w), 'san_diego' => $this->user('Sara Prueba', $w + ['warehouse_location' => 'san_diego']), 'tijuana' => $this->user('Tito Prueba', $w + ['warehouse_location' => 'tijuana']),
            'shopping' => $this->user('Vera Prueba', ['role' => 'employee', 'team' => 'shopping']), 'customer' => $this->user('Ana Ejemplo', ['role' => 'customer']), 'admin' => $this->user('Alma Prueba', ['role' => 'admin'])];
    }

    private function upload(User $u, string $number, array $extra = [])
    {
        return $this->actingAs($u)->post('/' . ($u->isAdmin() ? 'admin' : 'employee') . '/label-scans', ['image' => UploadedFile::fake()->createWithContent('label.jpg', base64_decode(self::JPEG)),
            'packages' => json_encode([['tracking_number' => $number, 'recipient_name' => 'Nadie Conocido']])] + $extra, ['Accept' => 'application/json']);
    }

    private function scan(string $location, string $number, ?User $by = null): LabelScan
    {
        return LabelScan::create(['location' => $location, 'tracking_number' => $number, 'created_by' => $by?->id]);
    }

    private function notice(string $number, string $at): MailboxNotice
    {
        return MailboxNotice::create(['source' => 'whatsapp', 'external_id' => uniqid('', true), 'received_at' => $at, 'tracking_number' => $number]);
    }

    // ---- the migration ------------------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\DataProvider('people')]
    public function test_the_migration_marks_only_the_one_it_was_meant_for(array $ten, bool $marked): void
    {
        DB::table('users')->delete();
        User::factory()->createQuietly(['id' => 9, 'name' => 'Erick Otro', 'role' => 'employee', 'team' => 'warehouse', 'warehouse_location' => 'tijuana']);
        if ($ten) User::factory()->createQuietly(['id' => 10] + $ten);
        User::factory()->createQuietly(['id' => 11, 'name' => 'Mau Prueba', 'role' => 'employee', 'team' => 'warehouse']);
        $this->mark();
        $this->assertSame($marked ? [10] : [], DB::table('users')->where('sees_all_warehouses', true)->pluck('id')->all());
        // and back
        $this->artisan('migrate:rollback', ['--path' => self::MARK, '--force' => true]);
        $this->assertFalse(Schema::hasColumn('users', 'sees_all_warehouses'));
    }

    public static function people(): array
    {
        $him = ['name' => 'Erick Prueba', 'role' => 'employee', 'team' => 'warehouse', 'warehouse_location' => 'tijuana'];

        return [
            'him' => [$him, true], 'his first name alone' => [['name' => 'erick'] + $him, true], 'spaces' => [['name' => ' Erick  Prueba'] + $him, true],
            'another name' => [['name' => 'Ericka Prueba'] + $him, false], 'his name second' => [['name' => 'Luis Erick'] + $him, false],
            'an admin' => [['role' => 'admin', 'team' => null] + $him, false], 'a customer' => [['role' => 'customer', 'team' => null] + $him, false],
            'shopping' => [['team' => 'shopping'] + $him, false], 'nobody there' => [[], false],
        ];
    }

    public function test_the_mark_only_works_for_a_warehouse_employee_and_no_form_sets_it(): void
    {
        $this->mark();
        foreach ($this->everybodyElse() as $who => $u) {
            $this->assertFalse($u->seesAllWarehouses(), $who);
            $u->fill(['sees_all_warehouses' => true]);
            $this->assertFalse($u->isDirty(), "$who by a form");
        }
        $customer = $this->user('Leo Ejemplo', ['role' => 'customer']);
        DB::table('users')->where('id', $customer->id)->update(['sees_all_warehouses' => true]); // even marked by mistake
        $this->assertFalse($customer->fresh()->seesAllWarehouses());
        $this->assertArrayNotHasKey('sees_all_warehouses', $customer->fresh()->toArray());
    }

    // ---- nobody else -------------------------------------------------------------------------------

    /** Every route the mark touches, as it answered before it existed: run with and without the column (code is deployed before the schema). */
    #[\PHPUnit\Framework\Attributes\DataProvider('schemas')]
    public function test_everybody_else_gets_the_same_answers(bool $column): void
    {
        if ($column) $this->mark();
        $people = $this->everybodyElse();
        $expected = [ //                              mau  san_diego tijuana shopping customer
            'GET /employee/mailbox-check'                 => [200, 200, 403, 403, 403],
            'GET /employee/mailbox-check/flags'           => [200, 200, 403, 403, 403],
            'GET /employee/mailbox-check/open'            => [200, 200, 403, 403, 403],
            'GET /employee/mailbox-check/visits/current'  => [200, 200, 403, 403, 403],
            'POST /employee/mailbox-check/visits'         => [403, 403, 403, 403, 403], // the guided pickup is for admins only
            'POST /employee/mailbox-check/resolutions'    => [422, 422, 403, 403, 403],
            'POST /employee/mailbox-check/pickups'        => [422, 422, 403, 403, 403],
            'GET /employee/label-scans'                   => [200, 200, 200, 403, 403],
            'GET /employee/label-scans/stats?day=2027-03-02' => [200, 200, 200, 403, 403],
            'GET /employee/label-scans/customers'         => [200, 200, 200, 403, 403],
            'POST /employee/label-scans'                  => [422, 422, 422, 403, 403],
            'GET /label-scans/arrivals?since=2027-03-01'  => [403, 403, 403, 403, 403],
            'GET /admin/label-scans'                      => [403, 403, 403, 403, 403],
            'GET /admin/mailbox-check'                    => [403, 403, 403, 403, 403],
        ];
        foreach ($expected as $route => $statuses) {
            [$method, $url] = explode(' ', $route);
            foreach (['mau', 'san_diego', 'tijuana', 'shopping', 'customer'] as $i => $who) $this->assertSame($statuses[$i], $this->actingAs($people[$who])->json($method, $url)->status(), "$route $who");
            $this->assertContains($this->actingAs($people['admin'])->json($method, $url)->status(), [200, 201, 422], "$route admin");
        }
        $this->assertFalse($this->actingAs($people['mau'])->getJson('/employee/mailbox-check/visits/current')->json('enabled'));
        $this->assertTrue($this->actingAs($people['admin'])->getJson('/admin/mailbox-check/visits/current')->json('enabled'));
    }

    public static function schemas(): array
    {
        return ['before the migration' => [false], 'after it' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('schemas')]
    public function test_an_employee_stays_in_his_own_warehouse_whatever_he_asks_for(bool $column): void
    {
        if ($column) $this->mark();
        $people = $this->everybodyElse();
        [$sd, $tj] = [$this->scan('san_diego', '1ZSD'), $this->scan('tijuana', '1ZTJ')];
        foreach (['mau' => [$sd, $tj, 'san_diego', 'tijuana'], 'tijuana' => [$tj, $sd, 'tijuana', 'san_diego']] as $who => [$own, $other, $here, $there]) {
            $as = $this->actingAs($people[$who]);
            foreach (['', "?location={$there}"] as $q) {
                $this->assertSame([$own->id], array_column($as->getJson("/employee/label-scans{$q}")->json('data.data'), 'id'), $who);
            }
            $this->assertSame($here, $as->getJson("/employee/label-scans/stats?day=2027-03-02&location={$there}")->json('data.location'));
            $as->putJson("/employee/label-scans/{$other->id}", ['recipient_name' => 'X'])->assertStatus(404);
            $as->postJson("/employee/label-scans/{$other->id}/candidates")->assertStatus(404);
            $as->deleteJson("/employee/label-scans/{$other->id}")->assertStatus(404);
            $as->putJson("/employee/label-scans/{$own->id}", ['location' => $there])->assertStatus(403);
            $this->upload($people[$who], "NEW{$who}", ['location' => $there])->assertStatus(201)->assertJsonPath('data.0.location', $here)->assertJsonPath('data.0.created_by', $people[$who]->id);
            LabelScan::where('tracking_number', "NEW{$who}")->delete();
        }
        // admins: Tijuana unless they say so, and both on the list
        $this->upload($people['admin'], 'ADM1')->assertJsonPath('data.0.location', 'tijuana');
        $this->upload($people['admin'], 'ADM2', ['location' => 'san_diego'])->assertJsonPath('data.0.location', 'san_diego');
        $this->assertCount(4, $this->actingAs($people['admin'])->getJson('/admin/label-scans')->json('data.data'));
        // a Tijuana label cannot join a San Diego pickup
        $visit = MailboxVisit::create(['location' => 'san_diego', 'started_at' => now(), 'started_by' => $people['mau']->id, 'people' => [$people['mau']->id], 'expected' => 1]);
        $this->upload($people['tijuana'], 'TJV', ['visit_id' => $visit->id])->assertJsonPath('data.0.location', 'tijuana')->assertJsonPath('visit', null);
        // whose a package is that went straight to Tijuana: not for San Diego
        $this->notice('1ZTEST000000000001', '2027-03-01 10:00:00');
        LabelScan::where('id', $tj->id)->update(['tracking_number' => '1ZTEST000000000001', 'image_url' => 'https://img.test/tj.jpg']);
        LabelScan::where('id', $sd->id)->update(['created_at' => '2027-03-01 21:00:00']);
        LabelScan::where('id', '!=', $sd->id)->where('location', 'san_diego')->delete();
        $rows = $this->actingAs($people['mau'])->getJson("/employee/mailbox-check/s{$sd->id}")->assertOk()->json('rows');
        $crossed = array_values(array_filter($rows, fn ($r) => $r['tijuana']));
        $this->assertCount(1, $crossed);
        $this->assertNull($crossed[0]['image_url']);
        $erick = $this->erick();
        $this->assertSame('https://img.test/tj.jpg', collect($this->actingAs($erick)->getJson("/employee/mailbox-check/s{$sd->id}")->json('rows'))->firstWhere('tijuana')['image_url']);
    }

    // ---- him ---------------------------------------------------------------------------------------

    public function test_he_reaches_san_diego_and_nothing_of_the_admins(): void
    {
        $erick = $this->erick();
        $this->actingAs($erick);
        $this->getJson('/user')->assertOk()->assertJsonPath('sees_all_warehouses', true)->assertJsonPath('warehouse_location', 'tijuana')->assertJsonPath('role', 'employee');
        foreach (['/employee/mailbox-check', '/employee/mailbox-check/flags', '/employee/mailbox-check/overview', '/employee/mailbox-check/visits/current', '/label-scans/arrivals?since=2027-03-01'] as $url) $this->getJson($url)->assertOk();
        foreach (['/admin/mailbox-check', '/admin/label-scans', '/admin/box-photos/day', '/shopping/dashboard'] as $url) $this->getJson($url)->assertStatus(403);
        $people = $this->everybodyElse();
        $this->actingAs($people['mau'])->getJson('/user')->assertJsonPath('sees_all_warehouses', false);
        $this->actingAs($people['tijuana'])->getJson('/employee/mailbox-check/overview')->assertStatus(403);
        $this->actingAs($people['customer'])->getJson('/employee/mailbox-check/overview')->assertStatus(403);
    }

    public function test_the_guided_pickup_is_on_for_him_while_it_is_only_for_admins(): void
    {
        $erick = $this->erick();
        $mau = $this->everybodyElse()['mau'];
        foreach (['admins' => [true, false], 'on' => [true, true], 'off' => [false, false]] as $mode => [$his, $maus]) {
            config(['mailbox.rails' => $mode]);
            $this->assertSame($his, $this->actingAs($erick)->getJson('/employee/mailbox-check/visits/current')->json('enabled'), $mode);
            $this->assertSame($maus, $this->actingAs($mau)->getJson('/employee/mailbox-check/visits/current')->json('enabled'), $mode);
        }
        // he joins the one that is open, and what he scans is San Diego's, in that pickup and in his name
        $visit = MailboxVisit::create(['location' => 'san_diego', 'started_at' => now(), 'started_by' => $mau->id, 'people' => [$mau->id], 'expected' => 3, 'counted' => 3]);
        config(['mailbox.rails' => 'admins']);
        $this->actingAs($erick)->postJson('/employee/mailbox-check/visits')->assertStatus(409);
        $this->actingAs($erick)->postJson('/employee/mailbox-check/visits', ['join' => $visit->id])->assertOk()->assertJsonPath('visit.id', $visit->id);
        $this->upload($erick, 'V1', ['visit_id' => $visit->id])->assertStatus(201)->assertJsonPath('data.0.location', 'san_diego')->assertJsonPath('data.0.creator.name', 'Erick Prueba')->assertJsonPath('visit.scanned', 1);
        // a pickup that cannot take it any more: still San Diego's
        $this->upload($erick, 'V2', ['visit_id' => 999])->assertJsonPath('data.0.location', 'san_diego');
    }

    public function test_his_scans_are_of_the_warehouse_he_says_and_his_own_when_he_does_not(): void
    {
        $erick = $this->erick();
        $this->upload($erick, 'A1')->assertJsonPath('data.0.location', 'tijuana')->assertJsonPath('data.0.created_by', $erick->id);
        $this->upload($erick, 'A2', ['location' => 'san_diego'])->assertJsonPath('data.0.location', 'san_diego')->assertJsonPath('data.0.created_by', $erick->id);
        $this->upload($erick, 'A3', ['location' => 'moon'])->assertJsonPath('data.0.location', 'tijuana');
        // the same box in the two warehouses is two scans
        $this->upload($erick, 'A2', ['location' => 'tijuana'])->assertStatus(201);
        $numbers = fn (string $q) => collect($this->actingAs($erick)->getJson("/employee/label-scans{$q}")->json('data.data'))->pluck('tracking_number')->sort()->values()->all();
        $this->assertSame(['A1', 'A2', 'A3'], $numbers(''));
        $this->assertSame(['A2'], $numbers('?location=san_diego'));
        $this->assertSame([3, 1], [$this->getJson('/employee/label-scans/stats?day=2027-03-02')->json('data.total'), $this->getJson('/employee/label-scans/stats?day=2027-03-02&location=san_diego')->json('data.total')]);
        $sd = LabelScan::where('location', 'san_diego')->first();
        $this->putJson("/employee/label-scans/{$sd->id}", ['recipient_name' => 'Ana'])->assertOk();
        $this->putJson("/employee/label-scans/{$sd->id}", ['location' => 'tijuana'])->assertStatus(403); // moving one stays the admins'
        $this->deleteJson("/employee/label-scans/{$sd->id}")->assertOk();
    }

    // ---- San Diego in one look ----------------------------------------------------------------------

    public function test_the_overview_says_what_waits_what_goes_on_and_what_is_missing_without_amounts(): void
    {
        $erick = $this->erick();
        $mau = $this->everybodyElse()['mau'];
        $look = fn () => $this->actingAs($erick)->getJson('/employee/mailbox-check/overview')->assertOk();
        $look()->assertJsonPath('visits', [])->assertJsonPath('missing', [])->assertJsonPath('missing_more', 0)->assertJsonPath('last', [])->assertJsonPath('enabled', true)->assertJsonPath('waiting', ['state' => 'stopped', 'count' => null]);

        foreach (range(1, 4) as $i) $this->notice('1ZTEST00000000000' . $i, "2027-03-02 0{$i}:00:00");
        $look()->assertJsonPath('waiting', ['state' => 'some', 'count' => 4])->assertJsonPath('last', []);

        // Mau is at it: as he goes, with no result yet
        $id = MailboxVisit::create(['location' => 'san_diego', 'started_at' => now(), 'started_by' => $mau->id, 'people' => [$mau->id], 'expected' => 4, 'counted' => 4, 'clerk_answer' => 'all', 'scanning_at' => now()])->id;
        foreach (range(1, 3) as $i) LabelScan::create(['location' => 'san_diego', 'tracking_number' => '1ZTEST00000000000' . $i, 'created_by' => $mau->id, 'visit_id' => $id]);
        $r = $look()->assertJsonPath('visits.0.id', $id)->assertJsonPath('visits.0.mine', false)->assertJsonPath('visits.0.by', 'Mau Prueba')->assertJsonPath('visits.0.scanned', 3)->assertJsonPath('visits.0.target', 4)->assertJsonPath('missing', [])->assertJsonPath('last', []);
        $this->assertArrayNotHasKey('paid', $r->json('visits.0'));

        // it ended with one he could not find
        Carbon::setTestNow('2027-03-02 20:20:00');
        $this->actingAs($mau)->postJson("/employee/mailbox-check/visits/{$id}/finish")->assertOk()->assertJsonPath('visit.left_count', 1);
        $r = $look()->assertJsonPath('visits', [])->assertJsonPath('missing.0.tracking', '1ZTEST000000000004')->assertJsonPath('last.0.scanned', 3)->assertJsonPath('last.0.missing', 1)->assertJsonPath('last.0.done', true)->assertJsonPath('last.0.by', 'Mau Prueba')->assertJsonPath('missing_more', 0);
        $this->assertStringNotContainsString('cents', $r->content());
        $this->assertStringNotContainsString('charged', $r->content());

        // "Found it", in his name; and undone
        $saved = $this->actingAs($erick)->postJson('/employee/mailbox-check/resolutions', ['notice_id' => $r->json('missing.0.notice_id'), 'reason' => 'found'])->assertStatus(201)->assertJsonPath('resolution.by', 'Erick Prueba');
        $look()->assertJsonPath('missing', [])->assertJsonPath('last.0.missing', 0)->assertJsonPath('missing_more', 0);
        $this->deleteJson('/employee/mailbox-check/resolutions/' . $saved->json('resolution.id'))->assertOk();
        $this->assertCount(1, $look()->json('missing'));
    }

    public function test_a_pickup_scanned_with_the_everyday_scanner_shows_as_it_goes(): void
    {
        $erick = $this->erick();
        $mau = $this->everybodyElse()['mau'];
        foreach (range(1, 4) as $i) $this->notice('1ZTEST00000000000' . $i, "2027-03-02 0{$i}:00:00");
        foreach (range(1, 3) as $i) $this->scan('san_diego', '1ZTEST00000000000' . $i, $mau);
        $look = fn () => $this->actingAs($erick)->getJson('/employee/mailbox-check/overview')->assertOk();
        $look()->assertJsonPath('visits', [])->assertJsonPath('last.0.done', false)->assertJsonPath('last.0.scanned', 3)->assertJsonPath('last.0.announced', 4)->assertJsonPath('last.0.by', 'Mau Prueba')->assertJsonPath('last.0.missing', 0)->assertJsonPath('missing', []);
        Carbon::setTestNow('2027-03-02 20:31:00'); // half an hour without another one: it is over
        $look()->assertJsonPath('last.0.done', true)->assertJsonPath('last.0.missing', 1)->assertJsonCount(1, 'missing');
    }

    public function test_missing_without_a_number_is_counted(): void
    {
        $erick = $this->erick();
        foreach (range(1, 3) as $i) MailboxNotice::create(['source' => 'whatsapp', 'external_id' => "b{$i}", 'received_at' => "2027-03-02 0{$i}:00:00", 'tracking_number' => null]);
        $v = MailboxVisit::create(['location' => 'san_diego', 'started_at' => now(), 'started_by' => $erick->id, 'people' => [$erick->id], 'expected' => 3, 'counted' => 3, 'clerk_answer' => 'all', 'scanning_at' => now()]);
        LabelScan::create(['location' => 'san_diego', 'tracking_number' => '1ZTEST000000000009', 'created_by' => $erick->id, 'visit_id' => $v->id]);
        $this->actingAs($erick)->getJson('/employee/mailbox-check/overview')->assertJsonPath('visits.0.mine', true)->assertJsonPath('missing_more', 0);
        $this->postJson("/employee/mailbox-check/visits/{$v->id}/finish")->assertOk();
        $this->getJson('/employee/mailbox-check/overview')->assertJsonPath('missing', [])->assertJsonPath('missing_more', 2)->assertJsonPath('last.0.missing', 2);
        // the receipt says only the scanned one was charged: nothing is missing
        \App\Models\MailboxPickup::create(['picked_up_at' => now()->addMinute(), 'charged_count' => 1, 'source' => 'receipt', 'external_id' => 'r1']);
        $this->getJson('/employee/mailbox-check/overview')->assertJsonPath('missing_more', 0)->assertJsonPath('last.0.missing', 0);
    }
}
