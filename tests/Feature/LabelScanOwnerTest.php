<?php

namespace Tests\Feature;

use App\Models\LabelScan;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\LiveShoppingTestCase;

/**
 * Fix a doubtful scan AT THE SCANNER (Alex 2026-12-08): candidates (name, city, phone last 4 — never full contact data), a tap =
 * manual assign, "not a customer / return / staff" = dismissed and never in the arrivals feed again.
 */
class LabelScanOwnerTest extends LiveShoppingTestCase
{
    private ?User $by = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_10_07_000000_create_label_scans_table.php', '2026_04_30_000000_create_personal_access_tokens_table.php', '2026_10_09_000000_add_warehouse_locations.php', '2026_11_25_000000_add_customer_match_to_label_scans.php', '2026_11_25_010000_add_cleared_at_to_label_scans.php', '2026_12_09_000000_label_match_confidence.php', '2026_12_13_000000_add_timing_to_label_scans.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('orders')) { // orders_for_label_match: the label matcher counts a customer's orders
            \Illuminate\Support\Facades\Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        }
        Storage::fake('spaces');
    }

    private function customer(string $name, string $phone, array $over = []): User
    {
        return User::factory()->createQuietly(array_merge(['role' => 'customer', 'name' => $name, 'phone' => $phone, 'municipio' => 'Tijuana'], $over));
    }

    private function scan(string $name, array $over = []): LabelScan
    {
        return LabelScan::create(array_merge(['location' => 'san_diego', 'recipient_name' => $name, 'tracking_number' => '1Z' . rand(100000, 999999),
            'match_status' => 'none', 'needs_check' => false, 'image_url' => 'https://x/y.jpg', 'created_by' => ($this->by ??= User::factory()->createQuietly(['role' => 'admin']))->id], $over));
    }

    private function admin(): User { return User::factory()->createQuietly(['role' => 'admin']); }

    public function test_two_fernando_garcias_are_both_offered_with_no_full_contact_data(): void
    {
        $guevara = $this->customer('Fernando Antonio Guevara Garcia', '+525533333333');
        $jose = $this->customer('José Fernando García Menéndez', '+525544444444', ['municipio' => null, 'estado' => 'Baja California']);
        $this->customer('Ana Torres', '+525500000000');
        $s = $this->scan('BOXLY Fernando Garcia', ['match_status' => 'ambiguous']);
        $r = $this->actingAs($this->admin())->postJson("/admin/label-scans/{$s->id}/candidates")->assertOk();
        $ids = array_column($r->json('data'), 'id');
        $this->assertSame([$guevara->id, $jose->id], $ids, 'strict first, then the second-given-name one');
        $this->assertSame(['id', 'name', 'city', 'phone_last4', 'why'], array_keys($r->json('data.0')));
        $this->assertSame('4444', $r->json('data.1.phone_last4'));
        $this->assertSame('Baja California', $r->json('data.1.city'));
        $this->assertStringNotContainsString('@', $r->getContent(), 'no email');
        $this->assertStringNotContainsString('5544444444', $r->getContent(), 'no full phone');
    }

    public function test_search_by_name_phone_digits_and_email(): void
    {
        $polet = $this->customer('Polet Mata Flores', '+526641234567', ['email' => 'polet@x.com']);
        $this->customer('Pedro Mata', '+526649999999');
        $s = $this->scan('BOXLY ???');
        $as = $this->actingAs($this->admin());
        $this->assertSame([$polet->id], array_column($as->postJson("/admin/label-scans/{$s->id}/candidates", ['q' => 'polet mat'])->json('data'), 'id'));
        $this->assertSame([$polet->id], array_column($as->postJson("/admin/label-scans/{$s->id}/candidates", ['q' => '4567'])->json('data'), 'id'));
        $this->assertSame([$polet->id], array_column($as->postJson("/admin/label-scans/{$s->id}/candidates", ['q' => 'polet@x'])->json('data'), 'id'));
        $this->assertCount(2, $as->postJson("/admin/label-scans/{$s->id}/candidates", ['q' => 'mata'])->json('data'));
    }

    public function test_a_tap_assigns_and_the_arrival_goes_out_a_dismissal_never_does(): void
    {
        $polet = $this->customer('Polet Mata Flores', '+526641234567');
        $picked = $this->scan('BOXLY P. MATA', ['needs_check' => true]);
        $returned = $this->scan('JOHN SMITH');
        $as = $this->actingAs($this->admin());
        $as->putJson("/admin/label-scans/{$picked->id}", ['user_id' => $polet->id, 'needs_check' => false])->assertOk()->assertJsonPath('data.match_status', 'manual');
        $as->putJson("/admin/label-scans/{$returned->id}", ['dismiss' => 'return'])->assertOk()->assertJsonPath('data.match_status', 'return')->assertJsonPath('data.user_id', null);
        $as->putJson("/admin/label-scans/{$returned->id}", ['dismiss' => 'nope'])->assertStatus(422);
        $feed = $as->getJson('/label-scans/arrivals?since=' . urlencode(now()->subHour()->toIso8601String()))->assertOk()->json('data');
        $this->assertSame([$picked->id], array_column($feed['customers'][0]['scans'] ?? [], 'id'), 'the tapped scan is sent');
        $this->assertSame([], $feed['unmatched'], 'the return is not asked about');
        $this->assertSame([], $feed['needs_check']);
    }

    public function test_another_warehouses_scan_is_refused(): void
    {
        $s = $this->scan('X Y', ['location' => 'tijuana']);
        $emp = User::factory()->createQuietly(['role' => 'admin', 'warehouse_location' => 'san_diego']);
        $this->actingAs($emp)->postJson("/admin/label-scans/{$s->id}/candidates")->assertOk(); // an admin sees both warehouses
    }

    public function test_to_ask_lists_what_nobody_has_said_until_somebody_does(): void
    {
        config(['label_scans.ask_from' => now('America/Tijuana')->subDays(3)->toDateString()]);
        $karla = $this->customer('Karla Modelo Prueba', '+525511111111');
        $unsure = $this->scan('SANS', ['match_status' => 'ambiguous', 'needs_check' => true]); // he said "I don't know" at the scanner
        $none = $this->scan('Karla Modelo', ['match_status' => 'none', 'location' => 'tijuana']);
        $this->scan('Ana', ['match_status' => 'manual', 'user_id' => $karla->id]);
        foreach (['staff', 'staff_ok', 'return', 'not_customer'] as $said) $this->scan('X', ['match_status' => $said]);
        LabelScan::whereKey($this->scan('Old')->id)->update(['created_at' => now()->subDays(5)]);
        $admin = $this->admin();
        $r = $this->actingAs($admin)->getJson('/admin/label-scans/to-ask')->assertOk();
        $this->assertSame([$unsure->id, $none->id], array_column($r->json('data'), 'id'));
        $this->assertSame($karla->id, $r->json('data.1.candidates.0.id'));

        $this->putJson("/admin/label-scans/{$unsure->id}", ['user_id' => $karla->id, 'needs_check' => false])->assertOk();
        $this->putJson("/admin/label-scans/{$none->id}", ['dismiss' => 'return'])->assertOk();
        $this->assertSame([], $this->getJson('/admin/label-scans/to-ask')->json('data'));
    }
}
