<?php

namespace Tests\Feature;

use App\Jobs\ShadowReadLabelScanJob;
use App\Models\LabelScan;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\LiveShoppingTestCase;

/** The local reader in SHADOW (2026-12-08): read + matched with the label rule, stored, never acted on; the report vs people. */
class LabelScanShadowTest extends LiveShoppingTestCase
{
    private ?User $by = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_10_07_000000_create_label_scans_table.php', '2026_04_30_000000_create_personal_access_tokens_table.php', '2026_10_09_000000_add_warehouse_locations.php', '2026_11_25_000000_add_customer_match_to_label_scans.php', '2026_11_25_010000_add_cleared_at_to_label_scans.php', '2026_12_09_000000_add_shadow_read_to_label_scans.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        Storage::fake('spaces');
        config(['services.label_reader' => ['url' => 'https://reader.test/read', 'token' => 'tok', 'shadow' => true]]);
    }

    private function scan(array $over = []): LabelScan
    {
        $shadow = array_filter($over, fn ($k) => str_starts_with($k, 'shadow_'), ARRAY_FILTER_USE_KEY); // not fillable: only the job writes them
        $s = LabelScan::create(array_merge(['location' => 'san_diego', 'recipient_name' => 'X', 'tracking_number' => '1Z' . rand(100000, 999999), 'match_status' => 'none',
            'needs_check' => false, 'image_url' => 'https://x/y.jpg', 'created_by' => ($this->by ??= User::factory()->createQuietly(['role' => 'admin']))->id], array_diff_key($over, $shadow)));
        if ($shadow) $s->forceFill($shadow)->save();
        return $s;
    }

    public function test_an_upload_queues_a_shadow_read_only_when_switched_on(): void
    {
        Queue::fake();
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $up = fn () => $this->actingAs($admin)->post('/admin/label-scans', ['location' => 'san_diego', 'batch' => 'b',
            'image' => UploadedFile::fake()->createWithContent('l.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==')), 'packages' => json_encode([['tracking_number' => '1Z' . rand(1000000, 9999999), 'recipient_name' => 'A B']])], ['Accept' => 'application/json']);
        $up()->assertCreated();
        Queue::assertPushed(ShadowReadLabelScanJob::class, 1);
        config(['services.label_reader.shadow' => false]);
        $up()->assertCreated();
        Queue::assertPushed(ShadowReadLabelScanJob::class, 1);
    }

    public function test_the_read_is_matched_with_the_label_rule_and_stored_only(): void
    {
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'Fernando Antonio Guevara Garcia']);
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'José Fernando García Menéndez']);
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        Http::fake(['reader.test/*' => Http::sequence()
            ->push(['name' => 'BOXLY Polet Mata Flores', 'tracking' => '1Z999', 'carrier' => 'ups', 'model' => 'rec-b4', 'ms' => 900])
            ->push(['name' => 'BOXLY Fernando Garcia', 'tracking' => null])
            ->push('nope', 500)]);
        $a = $this->scan(['match_status' => 'matched', 'user_id' => $polet->id]);
        $b = $this->scan();
        $c = $this->scan();
        foreach ([$a, $b, $c] as $s) (new ShadowReadLabelScanJob($s->id))->handle();
        $a->refresh(); $b->refresh(); $c->refresh();
        $this->assertSame(['matched', $polet->id, 'rec-b4', 900], [$a->shadow_status, (int) $a->shadow_customer_id, $a->shadow_model, (int) $a->shadow_ms]);
        $this->assertSame((int) $polet->id, (int) $a->user_id, 'the real match is untouched');
        $this->assertSame(['ambiguous', null], [$b->shadow_status, $b->shadow_customer_id], 'two Fernando Garcias: ask, never a pick');
        $this->assertSame('failed', $c->shadow_status);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer tok') && $r['image_url'] === 'https://x/y.jpg');
    }

    public function test_name_lines_2d_first_then_best_then_exactly_one_customer_across_lines(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        $ana = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Ana Ruiz Lopez']);
        $l = fn ($t, $src = 'ocr_line') => ['text' => $t, 'score' => 0.5, 'source' => $src];
        $this->assertSame(['Ana Ruiz Lopez', ['status' => 'matched', 'user_id' => $ana->id]],
            ShadowReadLabelScanJob::pickName(['name' => 'Polet Mata Flores', 'name_lines' => [$l('Ana Ruiz Lopez', 'barcode_2d')]]), 'the 2D name wins');
        $this->assertSame(['BOXLY Polet Mata Flores', ['status' => 'matched', 'user_id' => $polet->id]],
            ShadowReadLabelScanJob::pickName(['name' => 'Reference Codes', 'name_lines' => [$l('Reference Codes'), $l('BOXLY Polet Mata Flores')]]), 'best line names nobody: one customer across the lines');
        $this->assertSame('ambiguous', ShadowReadLabelScanJob::pickName(['name' => 'SAN YSIDRO', 'name_lines' => [$l('Polet Mata Flores'), $l('Ana Ruiz Lopez')]])[1]['status'], 'two customers across lines: ask');
        $this->assertSame('none', ShadowReadLabelScanJob::pickName(['name' => null])[1]['status']);
    }

    public function test_the_report_counts_only_people_as_truth_and_lists_disagreements(): void
    {
        $p = User::factory()->createQuietly(['role' => 'customer', 'name' => 'P Q']);
        $o = User::factory()->createQuietly(['role' => 'customer', 'name' => 'O R']);
        $this->scan(['match_status' => 'manual', 'user_id' => $p->id, 'shadow_status' => 'matched', 'shadow_customer_id' => $p->id, 'shadow_ms' => 800]); // right
        $wrong = $this->scan(['match_status' => 'manual', 'user_id' => $p->id, 'shadow_status' => 'matched', 'shadow_customer_id' => $o->id, 'shadow_ms' => 1200]); // wrong
        $this->scan(['match_status' => 'return', 'shadow_status' => 'none']); // a dismissal the local reader also left alone
        $this->scan(['match_status' => 'matched', 'user_id' => $p->id, 'shadow_status' => 'matched', 'shadow_customer_id' => $p->id]); // unconfirmed agree
        $r = $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->getJson('/admin/label-scans/shadow-report?since=' . urlencode(now()->subHour()->toIso8601String()))->assertOk();
        $r->assertJsonPath('data.confirmed.total', 3)->assertJsonPath('data.confirmed.local_right', 1)->assertJsonPath('data.confirmed.local_wrong', 1)
            ->assertJsonPath('data.confirmed.local_asked', 1)->assertJsonPath('data.unconfirmed.agree', 1)->assertJsonPath('data.review.0.id', $wrong->id);
    }
}
