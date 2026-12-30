<?php

namespace Tests\Feature;

use App\Models\LabelScan;
use App\Models\MailboxNotice;
use App\Models\MailboxPickup;
use App\Models\MailboxResolution;
use App\Models\User;
use App\Services\MailboxReconciler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\LiveShoppingTestCase;

/**
 * /admin|employee/mailbox-check: the PO box check over HTTP. The rules themselves: tests/Unit/MailboxReconcilerTest.php.
 *
 *   vendor/bin/phpunit tests/Feature/MailboxCheckTest.php
 */
class MailboxCheckTest extends LiveShoppingTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_04_30_000000_create_personal_access_tokens_table.php', '2026_10_07_000000_create_label_scans_table.php',
            '2026_10_09_000000_add_warehouse_locations.php', '2026_12_28_000000_create_mailbox_notices_table.php', '2026_12_28_010000_create_mailbox_pickups_table.php',
            '2026_12_28_020000_create_mailbox_resolutions_table.php', '2026_12_29_000000_create_mailbox_alerts_table.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        if (DB::getDriverName() === 'sqlite') DB::statement('PRAGMA ignore_check_constraints = ON'); // the test schema's role column predates 'employee'
        $this->admin = User::factory()->createQuietly(['role' => 'admin', 'name' => 'Admin']);
        Carbon::setTestNow('2027-03-31 20:00:00');
        config(['mailbox.start_at' => null]); // the whole history
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(?string $location): User
    {
        return User::factory()->createQuietly(['role' => 'employee', 'team' => 'warehouse', 'warehouse_location' => $location]);
    }

    private function ups(int $n): string
    {
        return '1ZTEST' . str_pad((string) ($n * 7919), 12, '0', STR_PAD_LEFT);
    }

    private function scan(string $at, ?string $tracking, array $extra = []): LabelScan
    {
        $scan = new LabelScan($extra + ['location' => 'san_diego', 'tracking_number' => $tracking, 'created_by' => $this->admin->id]);
        $scan->created_at = $scan->updated_at = $at;
        $scan->save();

        return $scan;
    }

    private function notice(string $at, ?string $tracking): MailboxNotice
    {
        return MailboxNotice::create(['source' => 'manual', 'external_id' => uniqid('', true), 'received_at' => $at, 'tracking_number' => $tracking]);
    }

    private function ingest(array $messages)
    {
        return $this->actingAs($this->admin)->postJson('/admin/mailbox-check/notices/ingest', ['messages' => $messages]);
    }

    private function upload(string $txt, array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/admin/mailbox-check/import' . (isset($extra['dry_run']) ? '?dry_run=1' : ''),
            ['file' => UploadedFile::fake()->createWithContent('chat.txt', $txt)] + $extra + (isset($extra['dry_run']) ? [] : ['sender' => 'Test PO Box']), ['Accept' => 'application/json']);
    }

    // ---- reading -----------------------------------------------------------------------------

    public function test_the_overview_a_chapter_and_the_flags(): void
    {
        $this->notice('2027-03-01 10:00:00', $this->ups(1));
        $gone = $this->notice('2027-03-01 11:00:00', $this->ups(2));
        $this->notice('2027-03-20 11:00:00', $this->ups(3));
        $s = $this->scan('2027-03-02 18:00:00', $this->ups(1), ['recipient_name' => 'Test Person', 'image_url' => 'https://img.test/1.jpg', 'barcodes' => ['x']]);
        $extra = $this->scan('2027-03-02 18:05:00', $this->ups(9));
        $this->scan('2027-03-02 18:06:00', $this->ups(20), ['location' => 'tijuana']); // the other warehouse's scans are not San Diego's
        MailboxPickup::create(['picked_up_at' => '2027-03-02 17:00:00', 'charged_count' => 4, 'charged_amount_cents' => 400]);

        $r = $this->actingAs($this->admin)->getJson('/admin/mailbox-check')->assertOk()
            ->assertJsonCount(1, 'chapters')->assertJsonPath('chapters.0.key', "s{$s->id}")->assertJsonPath('chapters.0.level', 'red')
            ->assertJsonPath('chapters.0.scanned_by', 'Admin')->assertJsonPath('chapters.0.pickups.0.charged_amount_cents', 400)
            ->assertJsonPath('chapters.0.counts', ['announced' => 2, 'charged' => 4, 'scanned' => 2, 'matched' => 1, 'missing' => 1, 'unannounced' => 1,
                'probable' => 0, 'late' => 0, 'in_tijuana' => 0, 'duplicate' => 0, 'unreadable' => 0, 'resolved' => 0, 'charged_gap' => 2, 'receipts_missing' => 0])
            ->assertJsonPath('open.counts.announced', 1)->assertJsonPath('last_notice_at', '2027-03-20T11:00:00Z')
            ->assertJsonPath('unresolved', ['missing' => 1, 'unannounced' => 1, 'probable' => 0, 'charged_gap' => 2])->assertJsonPath('next_before', null);
        $this->assertArrayNotHasKey('rows', $r->json('chapters.0'));

        $this->getJson("/admin/mailbox-check/s{$s->id}")->assertOk()->assertJsonCount(3, 'rows')->assertJsonPath('chapter.key', "s{$s->id}")
            ->assertJsonFragment(['id' => "c{$s->id}", 'status' => 'matched', 'recipient_name' => 'Test Person', 'image_url' => 'https://img.test/1.jpg']);
        $this->getJson("/admin/mailbox-check/s{$extra->id}")->assertOk()->assertJsonPath('chapter.key', "s{$s->id}");
        $this->getJson('/admin/mailbox-check/open')->assertOk()->assertJsonPath('rows.0.status', 'waiting');
        $flags = $this->getJson('/admin/mailbox-check/flags')->assertOk()->json('rows');
        $this->assertEqualsCanonicalizing(["n{$gone->id}", "c{$extra->id}"], array_column($flags, 'id'));
        $this->getJson('/admin/mailbox-check/s99999')->assertNotFound();
        $this->getJson('/admin/mailbox-check/whatever')->assertNotFound();
    }

    public function test_a_pickup_key_still_opens_its_chapter_once_it_is_scanned(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/admin/mailbox-check/pickups', ['picked_up_at' => '2027-03-31T10:00:00-07:00', 'charged_count' => 1])
            ->assertCreated()->assertJsonPath('pickup.picked_up_at', '2027-03-31T17:00:00Z')->json('pickup.id');
        $this->getJson("/admin/mailbox-check/p{$id}")->assertOk()->assertJsonPath('chapter.state', 'to_scan')->assertJsonPath('chapter.level', 'pending');
        $s = $this->scan('2027-03-31 19:00:00', $this->ups(1));
        $this->getJson("/admin/mailbox-check/p{$id}")->assertOk()->assertJsonPath('chapter.key', "s{$s->id}");
    }

    public function test_the_history_pages_through_every_chapter_once_even_across_a_quiet_year(): void
    {
        $keys = [];
        foreach (['2025-11-01', '2026-12-01', '2027-01-05', '2027-02-10', '2027-03-01', '2027-03-08', '2027-03-15'] as $day) {
            $keys[] = 's' . $this->scan("{$day} 18:00:00", null)->id;
        }
        $keys[] = 'p' . MailboxPickup::create(['picked_up_at' => '2027-03-20 17:00:00'])->id;
        $keys[] = 'p' . MailboxPickup::create(['picked_up_at' => '2027-03-20 17:00:00'])->id;
        foreach ([1, 2, 3, 50] as $limit) {
            $seen = [];
            $before = null;
            do {
                $r = $this->actingAs($this->admin)->getJson("/admin/mailbox-check?limit={$limit}" . ($before ? "&before={$before}" : ''))->assertOk()->assertJsonPath('open.key', 'open');
                $seen = [...$seen, ...array_column($r->json('chapters'), 'key')];
                $before = $r->json('next_before');
            } while ($before && count($seen) < 30);
            $this->assertEqualsCanonicalizing($keys, $seen, "limit {$limit}");
            $this->assertCount(count($keys), $seen);
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_the_rows(): void
    {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->getJson($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->notice('2027-03-01 10:00:00', $this->ups(1));
        $this->scan('2027-03-02 18:00:00', $this->ups(1));
        $few = [$count('/admin/mailbox-check'), $count('/admin/mailbox-check/flags'), $count('/admin/mailbox-check/open')];
        for ($i = 2; $i < 60; $i++) {
            $n = $this->notice('2027-03-01 10:00:00', $this->ups($i));
            $this->scan('2027-03-' . str_pad((string) (2 + $i % 20), 2, '0', STR_PAD_LEFT) . ' 18:00:00', $this->ups($i + 5));
            MailboxResolution::create(['notice_id' => $n->id, 'reason' => 'lost', 'created_by' => $this->admin->id]);
        }
        $this->assertSame($few, [$count('/admin/mailbox-check'), $count('/admin/mailbox-check/flags'), $count('/admin/mailbox-check/open')]);
        $this->assertLessThanOrEqual(12, max($few)); // two of them ask whether the guided pickups' migration ran
    }

    // ---- who ---------------------------------------------------------------------------------

    public function test_san_diego_works_with_it_tijuana_and_customers_do_not(): void
    {
        $sd = $this->employee(null);
        $this->actingAs($sd)->getJson('/employee/mailbox-check')->assertOk();
        $id = $this->postJson('/employee/mailbox-check/pickups', ['picked_up_at' => '2027-03-30T18:00:00Z', 'charged_count' => 5])->assertCreated()->json('pickup.id');
        $this->putJson("/employee/mailbox-check/pickups/{$id}", ['charged_count' => 6])->assertOk()->assertJsonPath('pickup.charged_count', 6)->assertJsonPath('pickup.picked_up_at', '2027-03-30T18:00:00Z');
        $this->getJson('/admin/mailbox-check')->assertForbidden();
        $this->postJson('/employee/mailbox-check/import')->assertStatus(405); // admin only: no such route
        $this->postJson('/admin/mailbox-check/notices/ingest', ['messages' => []])->assertForbidden();

        $tj = $this->employee('tijuana');
        foreach (['', '/open', '/flags'] as $path) $this->actingAs($tj)->getJson("/employee/mailbox-check{$path}")->assertForbidden();
        $this->deleteJson("/employee/mailbox-check/pickups/{$id}")->assertForbidden();
        $this->actingAs(User::factory()->createQuietly(['role' => 'customer']))->getJson('/employee/mailbox-check')->assertForbidden();
        $this->actingAs($sd)->deleteJson("/employee/mailbox-check/pickups/{$id}")->assertOk();
        $this->assertSame(0, MailboxPickup::count());
    }

    public function test_the_ingest_token_posts_notices_and_nothing_else(): void
    {
        $token = fn (array $abilities, ?User $u = null) => ($u ?? $this->admin)->createToken('t', $abilities)->plainTextToken;
        $call = function (string $token, string $method, string $url, array $data = []) {
            $this->app['auth']->forgetGuards();

            return $this->withHeader('Authorization', "Bearer {$token}")->json($method, $url, $data);
        };
        $url = '/admin/mailbox-check/notices/ingest';
        $body = ['messages' => [['message_id' => 'm1', 'received_at' => '2027-03-30T10:00:00Z']]];
        $limited = $token(['mailbox:ingest']);
        $call($limited, 'POST', $url, $body)->assertOk()->assertExactJson(['created' => 1, 'updated' => 0]);
        $call($limited, 'GET', '/admin/mailbox-check')->assertForbidden();
        $call($limited, 'POST', '/admin/mailbox-check/pickups', ['picked_up_at' => '2027-03-30'])->assertForbidden();
        $call($token(['*']), 'POST', $url, $body)->assertOk()->assertExactJson(['created' => 0, 'updated' => 0]);
        $call($token(['label-scans:arrivals']), 'POST', $url, $body)->assertForbidden();
        $call($token(['*'], User::factory()->createQuietly(['role' => 'customer'])), 'POST', $url, $body)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->postJson($url, $body)->assertUnauthorized();
    }

    // ---- settling ----------------------------------------------------------------------------

    public function test_a_row_is_settled_changed_and_opened_again(): void
    {
        $n = $this->notice('2027-03-01 10:00:00', $this->ups(1));
        $s = $this->scan('2027-03-02 18:00:00', $this->ups(2));
        $tj = $this->scan('2027-03-02 18:00:00', $this->ups(3), ['location' => 'tijuana']);
        $post = fn (array $d) => $this->actingAs($this->admin)->postJson('/admin/mailbox-check/resolutions', $d);
        $post(['reason' => 'lost'])->assertUnprocessable();
        $post(['notice_id' => $n->id, 'label_scan_id' => $s->id, 'reason' => 'lost'])->assertUnprocessable();
        $post(['notice_id' => $n->id, 'reason' => 'nope'])->assertUnprocessable();
        $post(['notice_id' => 999, 'reason' => 'lost'])->assertUnprocessable();
        $post(['label_scan_id' => $tj->id, 'reason' => 'lost'])->assertUnprocessable();

        $id = $post(['notice_id' => $n->id, 'reason' => 'lost'])->assertCreated()->json('resolution.id');
        $post(['notice_id' => $n->id, 'label_scan_id' => null, 'reason' => 'with_po_box', 'note' => 'they have it'])->assertCreated()->assertJsonPath('resolution.id', $id);
        $post(['label_scan_id' => $s->id, 'reason' => 'not_ours'])->assertCreated()->assertJsonPath('resolution.by', 'Admin');
        $this->getJson('/admin/mailbox-check')->assertJsonPath('unresolved', ['missing' => 0, 'unannounced' => 0, 'probable' => 0, 'charged_gap' => 0])->assertJsonPath('chapters.0.counts.resolved', 2)->assertJsonPath('chapters.0.level', 'ok');
        $this->getJson("/admin/mailbox-check/s{$s->id}")->assertJsonFragment(['reason' => 'with_po_box', 'note' => 'they have it']);
        $this->deleteJson("/admin/mailbox-check/resolutions/{$id}")->assertOk();
        $this->getJson('/admin/mailbox-check/flags')->assertJsonPath('rows.0.id', "n{$n->id}");
    }

    public function test_a_pickup_in_the_future_or_with_a_bad_count_is_refused(): void
    {
        $post = fn (array $d) => $this->actingAs($this->admin)->postJson('/admin/mailbox-check/pickups', $d)->assertUnprocessable();
        $post([]);
        $post(['picked_up_at' => '2028-03-30T10:00:00Z']);
        $post(['picked_up_at' => '2027-03-30T10:00:00Z', 'charged_count' => -1]);
    }

    // ---- notices in --------------------------------------------------------------------------

    public function test_a_blank_message_read_again_with_text_is_filled_in_not_repeated(): void
    {
        $m = ['message_id' => 'wamid.A', 'received_at' => '2027-03-30T10:00:00-07:00'];
        $this->ingest([$m, $m])->assertExactJson(['created' => 1, 'updated' => 0]);
        $row = MailboxNotice::sole();
        $this->assertSame(['whatsapp', 'wamid.A', '2027-03-30 17:00:00', null], [$row->source, $row->external_id, $row->received_at->format('Y-m-d H:i:s'), $row->tracking_number]);

        $full = $m + ['text' => "Paquetes: {$this->ups(1)} {$this->ups(2)} {$this->ups(3)}", 'raw_type' => 'text'];
        $this->ingest([$full])->assertExactJson(['created' => 2, 'updated' => 1]);
        $this->assertSame(['wamid.A#1' => $this->ups(1), 'wamid.A#2' => $this->ups(2), 'wamid.A#3' => $this->ups(3)], MailboxNotice::orderBy('id')->pluck('tracking_number', 'external_id')->all());
        $this->assertSame($row->id, MailboxNotice::where('external_id', 'wamid.A#1')->value('id'), 'the row keeps its id, and so what was settled on it');
        $this->assertSame(['ups'], MailboxNotice::pluck('carrier')->map(fn ($c) => strtolower($c))->unique()->all());
        $this->ingest([$full])->assertExactJson(['created' => 0, 'updated' => 0]);
        $this->ingest([$m])->assertExactJson(['created' => 0, 'updated' => 0]);
        $this->assertSame(0, MailboxNotice::whereNull('text')->count(), 'a blank copy never wipes the text');
    }

    public function test_numbers_suite_picked_out_only_count_without_the_text_and_when_sure(): void
    {
        $at = ['received_at' => '2027-03-30T10:00:00Z'];
        // with the text, only what we read in it
        $this->ingest([['message_id' => 'B', 'text' => $this->ups(1), 'tracking_numbers' => [strtolower($this->ups(1)), 'ODD-FORMAT-0001', '123456789012']] + $at])
            ->assertExactJson(['created' => 1, 'updated' => 0]);
        // without it, never a bare number nor an unknown format
        $this->ingest([['message_id' => 'C', 'tracking_numbers' => ['7919', '1234 5678 9012', '700000000012', '123456789012345', '12345678901234567890', 'ODD-FORMAT-0001', strtolower($this->ups(2))]] + $at,
            ['message_id' => 'D', 'text' => '  ', 'tracking_numbers' => ['123456789012']] + $at])->assertExactJson(['created' => 2, 'updated' => 0]);
        $this->assertSame(['B' => $this->ups(1), 'C' => $this->ups(2), 'D' => null], MailboxNotice::orderBy('id')->pluck('tracking_number', 'external_id')->all());
        $this->ingest([['message_id' => 'B2']])->assertUnprocessable();
    }

    public function test_when_the_text_arrives_it_replaces_what_suite_guessed(): void
    {
        $at = ['received_at' => '2027-03-30T10:00:00Z'];
        $this->ingest([['message_id' => 'A', 'tracking_numbers' => [$this->ups(1), $this->ups(2), $this->ups(3)]] + $at, ['message_id' => 'B', 'tracking_numbers' => [$this->ups(4), $this->ups(5)]] + $at])
            ->assertJson(['created' => 5]);
        $full = [['message_id' => 'A', 'text' => "Package {$this->ups(2)} and {$this->ups(6)}"] + $at, ['message_id' => 'B', 'text' => 'we close early'] + $at];
        $this->ingest($full)->assertOk();
        $rows = fn () => MailboxNotice::orderBy('external_id')->pluck('tracking_number', 'external_id')->all();
        $this->assertEqualsCanonicalizing([$this->ups(2), $this->ups(6), null], array_values($rows()));
        $this->assertCount(3, $rows());
        $before = $rows();
        // again, with and without the words, in any mix
        $this->ingest($full)->assertExactJson(['created' => 0, 'updated' => 0]);
        $this->ingest([['message_id' => 'A', 'tracking_numbers' => [$this->ups(1)]] + $at])->assertExactJson(['created' => 0, 'updated' => 0]);
        $this->ingest([['message_id' => 'A', 'text' => "Package {$this->ups(6)} and also {$this->ups(7)}"] + $at])->assertExactJson(['created' => 1, 'updated' => 0]);
        $this->assertSame($before, array_intersect_key($rows(), $before));
        // both copies in one call: the guess of the blank one does not count
        $this->ingest([['message_id' => 'Z', 'tracking_numbers' => [$this->ups(8)]] + $at, ['message_id' => 'Z', 'text' => $this->ups(9)] + $at])->assertJson(['created' => 1]);
        $this->assertSame($this->ups(9), MailboxNotice::firstWhere('external_id', 'Z')->tracking_number);
    }

    public function test_what_was_settled_on_a_blank_notice_is_open_again_once_it_has_a_number(): void
    {
        $this->ingest([['message_id' => 'w1', 'received_at' => '2027-03-30T17:00:06Z'], ['message_id' => 'w4', 'received_at' => '2027-03-30T18:30:06Z']]);
        foreach (['w1', 'w4'] as $id) MailboxResolution::create(['notice_id' => MailboxNotice::firstWhere('external_id', $id)->id, 'reason' => 'other']);
        $this->upload($this->chat(), ['dry_run' => 1])->assertJsonPath('reopened', 1);
        $this->assertSame(2, MailboxResolution::count());
        $this->upload($this->chat())->assertOk()->assertJsonPath('reopened', 1);
        $this->assertSame([MailboxNotice::firstWhere('external_id', 'w4')->id], MailboxResolution::pluck('notice_id')->all(), 'text without a number changes nothing');
    }

    private function chat(): string
    {
        return implode("\n", [
            '[3/30/27, 10:00:05 AM] Test PO Box: Package received ' . $this->ups(1),
            '[3/30/27, 10:00:40 AM] Test PO Box: Package received ' . $this->ups(2),
            '[3/30/27, 10:05:00 AM] Boxly: thank you',
            '[3/30/27, 11:00:00 AM] Test PO Box: Two packages ' . $this->ups(3) . ' and ' . $this->ups(4),
            '[3/30/27, 11:30:00 AM] Test PO Box: we close early today',
        ]);
    }

    public function test_an_exported_chat_is_previewed_then_imported_once(): void
    {
        $this->upload($this->chat(), ['dry_run' => 1])->assertOk()->assertJson(['messages' => 4, 'created' => 5, 'updated' => 0, 'without_tracking' => 1, 'sender' => 'Test PO Box'])
            ->assertJsonPath('sample.0.tracking', $this->ups(1))->assertJsonPath('sample.0.received_at', '2027-03-30T17:00:05Z')->assertJsonCount(2, 'senders');
        $this->assertSame(0, MailboxNotice::count(), 'a dry run saves nothing');
        $this->upload($this->chat())->assertOk()->assertJson(['created' => 5, 'updated' => 0])->assertJsonMissingPath('sample');
        $this->upload($this->chat())->assertOk()->assertJson(['created' => 0, 'updated' => 0]);
        $this->assertSame(5, MailboxNotice::count());
        $this->upload($this->chat(), ['sender' => 'Nobody'])->assertUnprocessable();
        $this->upload($this->chat(), ['sender' => null])->assertUnprocessable()->assertJsonValidationErrors('sender');
        $this->upload('hello')->assertUnprocessable();
        $this->upload("PK\x03\x04 zip")->assertUnprocessable();
    }

    public function test_the_export_fills_in_the_blank_notices_suite_saved(): void
    {
        $this->ingest([
            ['message_id' => 'w1', 'received_at' => '2027-03-30T17:00:06Z'], ['message_id' => 'w2', 'received_at' => '2027-03-30T17:00:42Z'],
            ['message_id' => 'w3', 'received_at' => '2027-03-30T18:00:03Z'], ['message_id' => 'w9', 'received_at' => '2027-03-30T23:00:00Z'],
        ])->assertJson(['created' => 4]);
        $this->upload($this->chat())->assertOk()->assertJson(['created' => 2, 'updated' => 3, 'filled' => 3, 'left_blank' => 0, 'warning' => null]); // w9 is after the export's last day; the second package of w3, and the message Suite never saw
        $this->assertSame([$this->ups(1), $this->ups(2)], [MailboxNotice::firstWhere('external_id', 'w1')->tracking_number, MailboxNotice::firstWhere('external_id', 'w2')->tracking_number]);
        $this->assertSame([$this->ups(3), $this->ups(4)], MailboxNotice::where('external_id', 'like', 'w3#%')->orderBy('external_id')->pluck('tracking_number')->all());
        $this->assertNull(MailboxNotice::firstWhere('external_id', 'w9')->text);
        $this->upload($this->chat())->assertOk()->assertJson(['created' => 0, 'updated' => 0]);
        $this->assertSame(6, MailboxNotice::count());
    }

    public function test_suite_messages_after_an_import_are_the_same_notices(): void
    {
        $this->upload($this->chat())->assertOk();
        $this->ingest([
            ['message_id' => 'w1', 'received_at' => '2027-03-30T17:00:06Z'], ['message_id' => 'w3', 'received_at' => '2027-03-30T18:00:03Z', 'text' => 'Two packages ' . $this->ups(3) . ' and ' . $this->ups(4)],
        ])->assertJson(['created' => 0]);
        $this->assertSame(5, MailboxNotice::count());
        $this->assertSame($this->ups(1), MailboxNotice::firstWhere('external_id', 'w1')->tracking_number);
        $this->assertSame(2, MailboxNotice::where('source', 'whatsapp')->where('external_id', 'like', 'w3#%')->count());
        $this->ingest([['message_id' => 'w1', 'received_at' => '2027-03-30T17:00:06Z']])->assertExactJson(['created' => 0, 'updated' => 0]);
        $this->upload($this->chat())->assertOk()->assertJson(['created' => 0, 'updated' => 0]);
    }

    /** An iOS (seconds) or Android (minutes) export of [[UTC time, text], ...]. */
    private function export(array $messages, bool $seconds, string $sender = 'Test PO Box'): string
    {
        return implode("\n", array_map(function ($m) use ($seconds, $sender) {
            $t = Carbon::createFromTimestampUTC($m[0])->setTimezone('America/Los_Angeles');

            return $seconds ? $t->format('[n/j/y, g:i:s A]') . " {$sender}: {$m[1]}" : $t->format('n/j/y, g:i A') . " - {$sender}: {$m[1]}";
        }, $messages));
    }

    public function test_a_second_of_skew_does_not_shift_the_texts(): void
    {
        $this->ingest([['message_id' => 'w1', 'received_at' => '2027-03-30T17:00:39Z'], ['message_id' => 'w2', 'received_at' => '2027-03-30T17:01:45Z']]);
        $t = strtotime('2027-03-30T17:00:40Z');
        $this->upload($this->export([[$t, "Package {$this->ups(1)}"], [$t + 66, "Package {$this->ups(2)}"]], true))->assertJson(['created' => 0, 'filled' => 2, 'left_blank' => 0]);
        $this->assertSame(['w1' => $this->ups(1), 'w2' => $this->ups(2)], MailboxNotice::pluck('tracking_number', 'external_id')->all());
    }

    /** 60 bursts of 12 packages, 1 to 20 s apart: [rows wrong or blank, twins, blanks left]. */
    private function bursts(bool $seconds, int $skew, int $lostInSuite, int $lostInExport): array
    {
        MailboxNotice::query()->delete();
        mt_srand(7);
        [$suite, $chat, $truth] = [[], [], []];
        for ($b = $n = 0; $b < 60; $b++) {
            $t = strtotime('2027-03-01T18:00:00Z') + $b * 7200 + mt_rand(0, 59);
            [$noSuite, $noChat] = [$b % 3 === 0 && $lostInSuite ? mt_rand(0, 11) : -1, $b % 3 === 1 && $lostInExport ? mt_rand(0, 11) : -1];
            for ($i = 0; $i < 12; $i++, $n++) {
                $t += mt_rand(5, 20);
                if ($i !== $noSuite) $suite[] = ['message_id' => "w{$n}", 'received_at' => gmdate('Y-m-d\TH:i:s\Z', $t + mt_rand(-$skew, $skew))];
                if ($i !== $noChat) $chat[] = [$t, 'Package ' . ($truth["w{$n}"] = $this->ups($n + 1))];
            }
        }
        foreach (array_chunk($suite, 400) as $part) $this->ingest($part)->assertOk();
        $created = $this->upload($this->export($chat, $seconds))->assertOk()->json('created');
        $rows = MailboxNotice::where('source', 'whatsapp')->get();
        $this->assertSame(count(array_unique(array_filter(MailboxNotice::pluck('tracking_number')->all()))), MailboxNotice::whereNotNull('tracking_number')->count(), 'every package once');
        $this->assertSame(count($chat), MailboxNotice::whereNotNull('tracking_number')->count(), 'and none lost');
        $wrong = $rows->filter(fn ($r) => $r->tracking_number !== ($truth[$r->external_id] ?? null))->count();

        // Suite sends everything again, now with its words: still every package once, each on its own message
        foreach ($suite as &$m) $m['text'] = isset($truth[$m['message_id']]) ? 'Package ' . $truth[$m['message_id']] : 'Package';
        unset($m);
        foreach (array_chunk($suite, 400) as $part) $this->ingest($part)->assertOk();
        $this->assertSame(count($chat), MailboxNotice::whereNotNull('tracking_number')->count(), 're-sent: nothing twice');
        // a message only Suite has may keep the place of one only the export has; every other is on its own
        $astray = MailboxNotice::where('source', 'whatsapp')->get()->filter(fn ($r) => $r->tracking_number !== ($truth[$r->external_id] ?? null))->count();
        $this->assertLessThanOrEqual($seconds ? 0 : $lostInExport * 20, $astray);
        $this->assertSame(0, $this->upload($this->export($chat, $seconds))->json('created'), 'imported again: nothing new');

        return [$wrong, $created, $rows->whereNull('text')->count()];
    }

    public function test_bursts_pair_one_to_one_with_skew_and_with_messages_missing(): void
    {
        $this->assertSame([0, 0, 0], $this->bursts(true, 0, 0, 0));
        $this->assertSame([0, 0, 0], $this->bursts(true, 2, 0, 0));
        $this->assertSame([0, 20, 0], $this->bursts(true, 2, 1, 0));
        $this->assertSame([0, 0, 20], $this->bursts(true, 2, 0, 1));
        $this->assertSame([0, 0, 0], $this->bursts(false, 0, 0, 0));
        $this->assertSame([0, 0, 0], $this->bursts(false, 2, 0, 0));
        // minutes only: which one of a minute is missing cannot be known, but no package is lost or doubled
        [$wrong, $twins, $blank] = $this->bursts(false, 0, 1, 1);
        fwrite(STDERR, "\n[mailbox] minute-only export, 20 messages missing on each side: {$wrong} of 700 rows on a neighbour, {$twins} created, {$blank} blank\n");
        $this->assertSame([20, 20], [$twins, $blank]);
    }

    public function test_an_export_of_another_time_zone_is_noticed(): void
    {
        $this->ingest([['message_id' => 'w1', 'received_at' => '2027-03-30T17:00:10Z'], ['message_id' => 'w2', 'received_at' => '2027-03-30T17:20:10Z']]);
        $t = strtotime('2027-03-30T18:00:10Z');
        $txt = $this->export([[$t, $this->ups(1)], [$t + 1200, $this->ups(2)]], true);
        $this->upload($txt, ['dry_run' => 1])->assertJson(['created' => 2, 'filled' => 0])->assertJsonPath('warning.code', 'time_zone')->assertJsonPath('warning.shift_hours', -1);
        $this->upload($txt, ['dry_run' => 1, 'tz' => 'America/Denver'])->assertJson(['created' => 0, 'filled' => 2, 'warning' => null]);
    }

    public function test_the_blank_notices_an_export_does_not_cover_are_counted(): void
    {
        $this->ingest(array_map(fn ($i) => ['message_id' => "w{$i}", 'received_at' => "2027-03-30T1{$i}:00:10Z"], range(1, 5)));
        $t = strtotime('2027-03-30T11:00:10Z');
        $this->upload($this->export([[$t, $this->ups(1)], [$t + 4 * 3600, $this->ups(2)]], true), ['dry_run' => 1])->assertJson(['created' => 0, 'filled' => 2, 'left_blank' => 3]);
    }

    public function test_the_po_box_on_file_is_suggested_and_a_person_confirms(): void
    {
        $t = strtotime('2027-03-30T11:00:00Z');
        $chat = fn (string $box) => $this->export([[$t, 'you have a package'], [$t + 60, 'another package']], true, $box) . "\n" . $this->export([[$t + 90, "Do you have {$this->ups(1)} and {$this->ups(2)}?"]], true, 'Boxly');
        $this->upload($chat('Test PO Box'), ['dry_run' => 1])->assertJson(['sender' => 'Boxly', 'sender_known' => false]);
        config(['mailbox.senders' => ['+1 (555) 010-0199', 'test po box']]);
        $this->upload($chat('Test PO Box'), ['dry_run' => 1])->assertJson(['sender' => 'Test PO Box', 'sender_known' => true, 'created' => 2]);
        $this->upload($chat('+1 555-010-0199'), ['dry_run' => 1])->assertJson(['sender' => '+1 555-010-0199', 'sender_known' => true]);
        $this->upload($chat('Test PO Box'), ['sender' => null])->assertUnprocessable();
    }

    public function test_a_long_chat_over_blank_notices_is_quick(): void
    {
        $t = strtotime('2027-03-20T00:00:00Z');
        [$rows, $chat] = [[], []];
        for ($i = 0; $i < 2000; $i++) {
            $rows[] = ['source' => 'whatsapp', 'external_id' => "w{$i}", 'received_at' => gmdate('Y-m-d H:i:s', $t + $i * 25)];
            $chat[] = [$t + $i * 25, "Package {$this->ups($i + 1)}"];
        }
        foreach (array_chunk($rows, 200) as $c) DB::table('mailbox_notices')->insert($c);
        foreach (['fill', 'again'] as $what) {
            $s = microtime(true);
            $this->upload($this->export($chat, false))->assertOk()->assertJson(['created' => 0, 'filled' => $what === 'fill' ? 2000 : 0]);
            fwrite(STDERR, sprintf("\n[mailbox] import of 2000 over 2000 (%s): %d ms\n", $what, $ms = (microtime(true) - $s) * 1000));
            $this->assertLessThan(8000, $ms);
        }
        $this->assertSame($this->ups(1500), MailboxNotice::firstWhere('external_id', 'w1499')->tracking_number);
    }

    public function test_a_charge_gap_is_settled_on_the_pickup_with_a_reason(): void
    {
        $this->notice('2027-03-29 10:00:00', $this->ups(1));
        $this->scan('2027-03-30 18:00:00', $this->ups(1));
        $id = $this->actingAs($this->admin)->postJson('/admin/mailbox-check/pickups', ['picked_up_at' => '2027-03-30T17:00:00Z', 'charged_count' => 3])->json('pickup.id');
        $this->getJson('/admin/mailbox-check')->assertJsonPath('unresolved.charged_gap', 2)->assertJsonPath('chapters.0.level', 'red');
        $this->putJson("/admin/mailbox-check/pickups/{$id}", ['gap_settled' => 2])->assertUnprocessable();
        $this->putJson("/admin/mailbox-check/pickups/{$id}", ['gap_settled' => 2, 'gap_note' => 'they charged twice'])->assertOk()->assertJsonPath('pickup.gap_note', 'they charged twice');
        $this->getJson('/admin/mailbox-check')->assertJsonPath('unresolved.charged_gap', 0)->assertJsonPath('chapters.0.level', 'ok')->assertJsonPath('chapters.0.pickups.0.gap_settled', 2);
    }

    public function test_the_flags_wait_for_the_scanning_and_list_a_doubt_once(): void
    {
        $this->notice('2027-03-29 10:00:00', $this->ups(1));
        $this->notice('2027-03-20 10:00:00', '1ZBBBB999912345678');
        $this->scan('2027-03-22 18:00:00', $this->ups(5), []);
        $late = $this->scan('2027-03-29 18:00:00', '1ZAAAA000012345678');
        $this->notice('2027-03-20 11:00:00', $this->ups(5));
        $this->scan('2027-03-31 19:50:00', $this->ups(6)); // ten minutes ago
        $flags = $this->actingAs($this->admin)->getJson('/admin/mailbox-check/flags')->json('rows');
        $this->assertSame([["n1", 'missing'], ["c{$late->id}", 'probable']], array_map(fn ($r) => [$r['id'], $r['status']], $flags));
        $this->assertSame('1ZBBBB999912345678', $flags[1]['notice']['tracking']);
        $this->getJson('/admin/mailbox-check')->assertJsonPath('unresolved', ['missing' => 1, 'unannounced' => 0, 'probable' => 1, 'charged_gap' => 0]); // one, though it shows in two chapters
        // confirmed twice in a row: the second time is what counts, even with the same words
        $this->postJson('/admin/mailbox-check/resolutions', ['label_scan_id' => $late->id, 'reason' => 'found'])->assertCreated();
        Carbon::setTestNow(now()->addHour());
        MailboxNotice::where('tracking_number', '1ZBBBB999912345678')->first()->touch();
        $probable = fn () => count(array_filter($this->getJson('/admin/mailbox-check/flags')->json('rows'), fn ($r) => $r['status'] === 'probable'));
        $this->assertSame(1, $probable());
        $this->postJson('/admin/mailbox-check/resolutions', ['label_scan_id' => $late->id, 'reason' => 'found'])->assertCreated();
        $this->assertSame(0, $probable());
    }

    public function test_a_long_history_is_quick(): void
    {
        $rows = $scans = [];
        for ($i = 0; $i < 3000; $i++) {
            $day = Carbon::parse('2027-03-30 18:00')->subDays(intdiv($i, 20));
            $rows[] = ['source' => 'manual', 'external_id' => "x{$i}", 'received_at' => $day->copy()->subDay(), 'tracking_number' => $this->ups($i)];
            $scans[] = ['location' => 'san_diego', 'tracking_number' => $this->ups($i), 'created_at' => $day->copy()->addSeconds($i % 20), 'barcodes' => json_encode([$this->ups($i)])];
        }
        foreach (array_chunk($rows, 200) as $c) DB::table('mailbox_notices')->insert($c);
        foreach (array_chunk($scans, 200) as $c) DB::table('label_scans')->insert($c);
        $t = microtime(true);
        $r = app(MailboxReconciler::class)->index(20);
        $ms = (microtime(true) - $t) * 1000;
        $this->assertCount(20, $r['chapters']);
        $this->assertSame(['ok'], array_values(array_unique(array_column($r['chapters'], 'level'))));
        $this->assertLessThan(2000, $ms);
        fwrite(STDERR, sprintf("\n[mailbox] 3000 scans + 3000 notices: %d ms\n", $ms));
    }

    // ---- receipts ----------------------------------------------------------------------------

    private function receipts(array $rows)
    {
        return $this->actingAs($this->admin)->postJson('/admin/mailbox-check/receipts/ingest', ['receipts' => array_map(
            fn ($r) => ['receipt_id' => $r[0], 'paid_at' => $r[1], 'package_fee_cents' => $r[2], 'total_cents' => $r[3] ?? $r[2], 'currency' => 'USD'], $rows)]);
    }

    public function test_a_receipt_is_the_charged_count_of_its_pickup(): void
    {
        $this->notice('2027-03-02 10:00:00', null);
        foreach ([0, 1, 2] as $i) $this->scan("2027-03-02 23:2{$i}:00", $this->ups($i + 1));
        $this->receipts([['aB1', '2027-03-02T23:28:00Z', 500, 2500]])->assertOk()->assertJson(['created' => 1]); // rent on the same receipt: not packages
        $c = $this->actingAs($this->admin)->getJson('/admin/mailbox-check')->json('chapters.0');
        $this->assertSame([5, 3, 'red', 'receipt'], [$c['counts']['charged'], $c['counts']['scanned'], $c['level'], $c['pickups'][0]['source']]);

        $this->receipts([['aB1', '2027-03-02T23:28:00Z', 500]])->assertJson(['created' => 0, 'unchanged' => 1]);
        $this->receipts([['Ab1', '2027-03-04T23:28:00Z', 700]])->assertJson(['created' => 1]); // another receipt, not the same id in other case
        $this->assertSame(2, MailboxPickup::count());
    }

    public function test_a_receipt_joins_the_visit_typed_by_hand_and_keeps_what_a_person_wrote(): void
    {
        $near = MailboxPickup::create(['picked_up_at' => '2027-03-02 22:00:00', 'charged_count' => 40, 'note' => 'two bags', 'gap_settled' => 2, 'gap_note' => 'envelopes']);
        $far = MailboxPickup::create(['picked_up_at' => '2027-03-10 08:00:00', 'charged_count' => 12]);
        $other = MailboxPickup::create(['picked_up_at' => '2027-03-20 08:00:00', 'charged_count' => 9]);
        $this->receipts([['r1', '2027-03-02T23:28:00Z', 4200], ['r2', '2027-03-10T23:00:00Z', 1200], ['r3', '2027-03-20T23:00:00Z', 1100]])->assertJson(['created' => 1, 'updated' => 2]);
        $this->assertSame([42, 'two bags', 2, 'receipt'], [$near->refresh()->charged_count, $near->note, $near->gap_settled, $near->source]);
        $this->assertSame('receipt', $far->refresh()->source);
        $this->assertSame('manual', $other->refresh()->source, 'another count, 15 h apart: another visit');
    }

    public function test_receipts_without_packages_or_with_cents_and_who_may_send_them(): void
    {
        $this->receipts([['rent', '2027-03-02T23:28:00Z', 0, 3000], ['odd', '2027-03-03T23:28:00Z', 450]])->assertJson(['created' => 1, 'skipped' => 1, 'skipped_ids' => ['rent']]);
        $this->assertNull(MailboxPickup::first()->charged_count);
        $this->receipts([['ok', '2027-03-02T23:28:00Z', 100], ['bad', 'nonsense', 100]])->assertStatus(422);
        $this->assertSame(1, MailboxPickup::count(), 'all or nothing');
        $this->actingAs($this->employee('san_diego'))->postJson('/admin/mailbox-check/receipts/ingest', ['receipts' => []])->assertStatus(403);
    }

    // ---- it got to Tijuana -------------------------------------------------------------------

    public function test_a_package_that_got_to_tijuana_and_who_sees_whose_it_is(): void
    {
        $this->notice('2027-03-01 10:00:00', $this->ups(1));
        $this->notice('2027-03-01 11:00:00', $this->ups(2));
        $s = $this->scan('2027-03-02 18:00:00', $this->ups(1), ['image_url' => 'https://img.test/sd.jpg']);
        $t = $this->scan('2027-03-04 18:00:00', $this->ups(2), ['location' => 'tijuana', 'recipient_name' => 'Somebody Private', 'image_url' => 'https://img.test/tj.jpg']);
        MailboxPickup::create(['picked_up_at' => '2027-03-02 17:00:00', 'charged_count' => 2]);
        $row = function (User $who, string $ns) use ($s) {
            $r = $this->actingAs($who)->getJson("/{$ns}/mailbox-check/s{$s->id}")->assertOk();
            $this->assertStringNotContainsString('Somebody', $r->content());

            return collect($r->json('rows'))->firstWhere('status', 'in_tijuana');
        };
        $this->assertSame([$t->id, 'https://img.test/tj.jpg'], [$row($this->admin, 'admin')['tijuana']['id'], $row($this->admin, 'admin')['image_url']]);
        $this->assertSame([$t->id, null], [$row($this->employee('san_diego'), 'employee')['tijuana']['id'], $row($this->employee('san_diego'), 'employee')['image_url']]);
        $this->actingAs($this->admin)->getJson('/admin/mailbox-check')->assertJsonPath('unresolved', ['missing' => 0, 'unannounced' => 0, 'probable' => 0, 'charged_gap' => 0])
            ->assertJsonPath('chapters.0.level', 'amber')->assertJsonPath('chapters.0.reasons', ['not_scanned_in_san_diego'])->assertJsonPath('chapters.0.counts.in_tijuana', 1);
        $this->getJson('/admin/mailbox-check/flags')->assertJsonCount(0, 'rows');
    }

    // ---- the reader on WhatsApp Web ------------------------------------------------------------

    private function web(array $rows)
    {
        return $this->actingAs($this->admin)->postJson('/admin/mailbox-check/notices/ingest-web', ['messages' => array_map(fn ($r) => ['message_id' => $r[0],
            'text' => "Your package is ready for pickup\nTracking Number: {$r[1]}\n\nPickup Location: cc\nPackage Fee: \$1.0\n\nDate Received: {$r[2]}\n\nDO NOT REPLY to this message"], $rows)]);
    }

    private function said(): array
    {
        return MailboxNotice::orderBy('received_at')->orderBy('id')->get()->map(fn ($n) => [$n->external_id, $n->tracking_number])->all();
    }

    public function test_the_reader_fills_in_suites_blank_notice_whichever_comes_first(): void
    {
        // Mar 30 2027: San Diego is UTC-7. Two notices 75 s apart, Suite 3-4 s after what they say
        $this->ingest([['message_id' => 'A', 'received_at' => '2027-03-30T18:48:31Z']]);
        $this->web([['w1', $this->ups(1), 'Mar 30, 2027 11:48:27 AM'], ['w2', $this->ups(2), 'Mar 30, 2027 11:49:43 AM']])->assertJson(['created' => 1, 'filled' => 1]);
        $this->assertSame([['A', $this->ups(1)], ['web-w2', $this->ups(2)]], $this->said(), 'the second is here before its blank copy, and does not take the first');
        $this->ingest([['message_id' => 'B', 'received_at' => '2027-03-30T18:49:46Z']])->assertJson(['created' => 0]);
        $this->assertSame([['A', $this->ups(1)], ['B', $this->ups(2)]], $this->said());
        for ($i = 0; $i < 2; $i++) $this->web([['w1', $this->ups(1), 'Mar 30, 2027 11:48:27 AM'], ['w2', $this->ups(2), 'Mar 30, 2027 11:49:43 AM']])->assertJson(['created' => 0, 'skipped_ids' => []]);
        $this->assertCount(2, $this->said());
    }

    public function test_a_neighbours_blank_is_not_taken_and_a_slow_copy_is_still_the_same_package(): void
    {
        Carbon::setTestNow('2027-03-31 19:51:45'); // as it happens
        $this->ingest([['message_id' => 'A', 'received_at' => '2027-03-31T19:50:02Z']]);
        $this->web([['w2', $this->ups(2), 'Mar 31, 2027 12:50:52 PM']])->assertJson(['created' => 1]); // w1 was not read yet
        $this->web([['w1', $this->ups(1), 'Mar 31, 2027 12:50:00 PM'], ['w2', $this->ups(2), 'Mar 31, 2027 12:50:52 PM']])->assertJson(['created' => 0, 'filled' => 1]);
        $this->ingest([['message_id' => 'B', 'received_at' => '2027-03-31T19:51:40Z']])->assertJson(['created' => 1]); // Meta took 48 s: looks like another one…
        Carbon::setTestNow('2027-03-31 20:05:00');
        $this->web([['w2', $this->ups(2), 'Mar 31, 2027 12:50:52 PM']]); // …until it stays alone
        $this->assertSame([['A', $this->ups(1)], ['B', $this->ups(2)]], $this->said());
    }

    public function test_the_reader_only_counts_package_notices_and_a_later_export_adds_nothing(): void
    {
        $r = $this->actingAs($this->admin)->postJson('/admin/mailbox-check/notices/ingest-web', ['messages' => [['message_id' => 'x', 'text' => 'We are closed now, Tracking Number: later'], ['message_id' => 'y', 'text' => 'ok']]]);
        $r->assertOk()->assertJson(['created' => 0, 'skipped_ids' => ['x', 'y']]);
        $this->web([['w1', $this->ups(1), 'Mar 30, 2027 11:48:27 AM'], ['w9', 'eb%1zz', 'Mar 30, 2027 11:55:00 AM']])->assertJson(['created' => 2]);
        $t = "[3/30/27, 11:48:31 AM] Test PO Box: Your package is ready for pickup\nTracking Number: {$this->ups(1)}\n\nPickup Location: cc\nPackage Fee: \$1.0\n\nDate Received: Mar 30, 2027 11:48:27 AM\n\nDO NOT REPLY to this message\n";
        $this->upload($t)->assertJson(['created' => 0]);
        $this->assertCount(2, $this->said());
        $this->actingAs($this->employee('san_diego'))->postJson('/admin/mailbox-check/notices/ingest-web', ['messages' => []])->assertStatus(403);
    }

    public function test_a_clean_start_hides_older_pickups_and_keeps_what_is_still_waiting(): void
    {
        $this->notice('2027-03-28 10:00:00', $this->ups(1));
        $this->notice('2027-03-28 11:00:00', $this->ups(2));
        $s = $this->scan('2027-03-28 20:00:00', $this->ups(1));
        MailboxPickup::create(['picked_up_at' => '2027-03-28 20:05:00', 'charged_count' => 2, 'source' => 'receipt', 'external_id' => 'r']);
        $this->notice('2027-03-28 23:00:00', $this->ups(3)); // after that visit, before the start
        config(['mailbox.start_at' => '2027-03-29T07:00:00Z']);
        $get = fn (string $path = '') => $this->actingAs($this->admin)->getJson("/admin/mailbox-check{$path}");
        $r = $get()->assertOk();
        $this->assertSame([[], 1, 0, 0], [$r->json('chapters'), $r->json('open.counts.announced'), $r->json('unresolved.missing'), $r->json('unresolved.charged_gap')]);
        $this->assertSame([], $get('/flags')->json('rows'));
        $get("/s{$s->id}")->assertStatus(404);
        config(['mailbox.start_at' => null]);
        $this->assertCount(1, $get()->json('chapters'));
    }
}
