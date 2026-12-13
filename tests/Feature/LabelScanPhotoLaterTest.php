<?php

namespace Tests\Feature;

use App\Models\LabelScan;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\LiveShoppingTestCase;

/** Weak warehouse signal (2026-12-13): the reading is saved first (no photo), the photo follows; the phone's timing is kept. */
class LabelScanPhotoLaterTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_10_07_000000_create_label_scans_table.php', '2026_04_30_000000_create_personal_access_tokens_table.php', '2026_10_09_000000_add_warehouse_locations.php', '2026_11_25_000000_add_customer_match_to_label_scans.php', '2026_11_25_010000_add_cleared_at_to_label_scans.php', '2026_12_09_000000_label_match_confidence.php', '2026_12_13_000000_add_timing_to_label_scans.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('orders')) {
            \Illuminate\Support\Facades\Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        }
        Storage::fake('spaces');
    }

    private function jpeg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('l.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q=='));
    }

    public function test_the_reading_is_saved_without_a_photo_and_the_photo_joins_it_later(): void
    {
        $mau = User::factory()->createQuietly(['role' => 'admin']);
        $r = $this->actingAs($mau)->postJson('/admin/label-scans', ['location' => 'san_diego', 'batch' => 'b',
            'packages' => [['tracking_number' => '9400111', 'carrier' => 'usps', 'recipient_name' => 'Ana Ruiz'], ['tracking_number' => '1Z999', 'carrier' => 'ups', 'recipient_name' => 'Ana Ruiz']],
            'timing' => ['read_ms' => 2400.6, 'data_ms' => 830, 'bogus key!' => 5, 'note' => 'text is dropped']])->assertCreated();
        $ids = array_column($r->json('data'), 'id');
        $this->assertCount(2, $ids);
        $this->assertNull(LabelScan::find($ids[0])->image_url);
        $this->assertSame(['read_ms' => 2401, 'data_ms' => 830], LabelScan::find($ids[0])->timing);

        $this->actingAs($mau)->post('/admin/label-scans/photo', ['image' => $this->jpeg(), 'ids' => $ids, 'timing' => ['photo_ms' => 3100, 'photo_bytes' => 91000]])->assertOk();
        $a = LabelScan::find($ids[0]); $b = LabelScan::find($ids[1]);
        $this->assertNotNull($a->image_url);
        $this->assertSame($a->image_url, $b->image_url, 'one photo, both packages on it');
        $this->assertSame(['read_ms' => 2401, 'data_ms' => 830, 'photo_ms' => 3100, 'photo_bytes' => 91000], $a->timing);
        Storage::disk('spaces')->assertExists($a->image_path);

        // a retry (the network dropped the answer) never replaces the photo
        $this->actingAs($mau)->post('/admin/label-scans/photo', ['image' => $this->jpeg(), 'ids' => $ids])->assertOk()->assertJsonPath('already', true);
        $this->assertSame($a->image_url, LabelScan::find($ids[0])->image_url);
    }

    public function test_only_your_own_rows_get_your_photo(): void
    {
        $mau = User::factory()->createQuietly(['role' => 'admin']);
        $other = User::factory()->createQuietly(['role' => 'admin']);
        $id = $this->actingAs($other)->postJson('/admin/label-scans', ['packages' => [['tracking_number' => '555', 'recipient_name' => 'X']]])->json('data.0.id');
        $this->actingAs($mau)->post('/admin/label-scans/photo', ['image' => $this->jpeg(), 'ids' => [$id]])->assertOk();
        $this->assertNull(LabelScan::find($id)->image_url);
    }

    public function test_the_old_way_photo_and_reading_together_still_works(): void
    {
        $mau = User::factory()->createQuietly(['role' => 'admin']);
        $this->actingAs($mau)->post('/admin/label-scans', ['image' => $this->jpeg(), 'packages' => json_encode([['tracking_number' => '777', 'recipient_name' => 'Y']])])
            ->assertCreated()->assertJsonPath('data.0.tracking_number', '777');
        $this->assertNotNull(LabelScan::where('tracking_number', '777')->value('image_url'));
    }
}
