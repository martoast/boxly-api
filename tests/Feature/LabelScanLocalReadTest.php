<?php

namespace Tests\Feature;

use App\Models\LabelScan;
use App\Models\User;
use App\Services\CustomerNameMatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\LiveShoppingTestCase;

/** Labels read ON THE PHONE (2026-12-08, no OpenAI): name_lines matched with the label rule at upload. */
class LabelScanLocalReadTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_10_07_000000_create_label_scans_table.php', '2026_04_30_000000_create_personal_access_tokens_table.php', '2026_10_09_000000_add_warehouse_locations.php', '2026_11_25_000000_add_customer_match_to_label_scans.php', '2026_11_25_010000_add_cleared_at_to_label_scans.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        Storage::fake('spaces');
    }

    private function upload(array $packages)
    {
        return $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->post('/admin/label-scans', ['location' => 'san_diego', 'batch' => 'b',
            'image' => UploadedFile::fake()->createWithContent('l.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==')),
            'packages' => json_encode($packages)], ['Accept' => 'application/json']);
    }

    public function test_the_phones_lines_are_matched_with_the_label_rule(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'Fernando Antonio Guevara Garcia']);
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'José Fernando García Menéndez']);
        $l = fn ($t, $s = 'ocr_line') => ['text' => $t, 'score' => 0.5, 'source' => $s];
        $r = $this->upload([
            ['tracking_number' => '1Z0001', 'recipient_name' => 'Reference Codes', 'name_lines' => [$l('Reference Codes'), $l('BOXLY POLET MATA FLORES', 'ocr_anchor')]],
            ['tracking_number' => '1Z0002', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => [$l('BOXLY Fernando Garcia', 'ocr_anchor')]],
        ])->assertCreated();
        $this->assertSame(['matched', $polet->id, 'BOXLY POLET MATA FLORES'], [$r->json('data.0.match_status'), $r->json('data.0.user_id'), $r->json('data.0.recipient_name')]);
        $this->assertSame(['ambiguous', null], [$r->json('data.1.match_status'), $r->json('data.1.user_id')], 'two Fernando Garcias: the card asks');
    }

    public function test_without_lines_the_old_path_is_unchanged(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        $this->upload([['tracking_number' => '1Z0003', 'recipient_name' => 'BOXLY POLET MATA FLORES']])->assertCreated()->assertJsonPath('data.0.user_id', $polet->id);
    }

    public function test_pick_name_rules(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        $ana = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Ana Ruiz Lopez']);
        $l = fn ($t, $src = 'ocr_line') => ['text' => $t, 'score' => 0.5, 'source' => $src];
        $this->assertSame(['Ana Ruiz Lopez', ['status' => 'matched', 'user_id' => $ana->id]], CustomerNameMatch::pickName(['name' => 'Polet Mata Flores', 'name_lines' => [$l('Ana Ruiz Lopez', 'barcode_2d')]]), 'the 2D name wins');
        $this->assertSame('ambiguous', CustomerNameMatch::pickName(['name' => 'SAN YSIDRO', 'name_lines' => [$l('Polet Mata Flores'), $l('Ana Ruiz Lopez')]])[1]['status'], 'two customers across lines: ask');
        $this->assertSame(['status' => 'matched', 'user_id' => $polet->id], CustomerNameMatch::pickName(['name' => 'BOXLY Polet Mata Flores'])[1]);
    }
}
