<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\LiveShoppingTestCase;

/** The Telemetry page's figures (2026-12-19): AI search → paid box, time per order step, unpaid invoices, repeat boxes, scans. */
class AdminTelemetryTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['label_scans', 'order_status_events', 'orders'] as $t) Schema::dropIfExists($t);
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('status')->default('collecting'); $t->string('order_type')->nullable();
            $t->decimal('box_price', 10, 2)->nullable(); $t->timestamp('paid_at')->nullable(); $t->timestamps();
        });
        foreach (['2026_07_22_000000_create_order_status_events_table', '2026_10_07_000000_create_label_scans_table', '2026_10_09_000000_add_warehouse_locations', '2026_11_25_000000_add_customer_match_to_label_scans',
            '2026_11_25_010000_add_cleared_at_to_label_scans', '2026_12_09_000000_label_match_confidence', '2026_12_13_000000_add_timing_to_label_scans'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/$m.php", '--force' => true]);
        }
        $this->travelTo('2026-12-19 12:00:00');
    }

    private function order(User $u, string $status, ?string $paid = null): int
    {
        return DB::table('orders')->insertGetId(['user_id' => $u->id, 'status' => $status, 'order_type' => 'shipping', 'box_price' => 2400, 'paid_at' => $paid, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function event(int $order, User $u, ?string $from, string $to, string $at): void
    {
        DB::table('order_status_events')->insert(['order_id' => $order, 'user_id' => $u->id, 'from_status' => $from, 'to_status' => $to, 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_the_figures(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $ana = User::factory()->createQuietly(['role' => 'customer', 'created_at' => '2026-10-02']);   // searched in Oct, paid two boxes
        $beto = User::factory()->createQuietly(['role' => 'customer', 'created_at' => '2026-10-05']);  // searched in Oct, never paid
        $caro = User::factory()->createQuietly(['role' => 'customer', 'created_at' => '2026-10-07']);  // never searched, paid one
        $lab = User::factory()->createQuietly(['role' => 'customer', 'email' => 'x+boxlylab@gmail.com']);
        foreach ([[$ana, '2026-10-03'], [$beto, '2026-10-06'], [$lab, '2026-10-06']] as [$u, $at]) {
            Conversation::forceCreate(['user_id' => $u->id, 'title' => 't', 'created_at' => $at, 'updated_at' => $at]);
        }
        $a1 = $this->order($ana, 'paid', '2026-10-20');
        $this->event($a1, $ana, 'awaiting_packages', 'packages_complete', '2026-10-10');
        $this->event($a1, $ana, 'packages_complete', 'awaiting_payment', '2026-10-12');
        $this->event($a1, $ana, 'awaiting_payment', 'paid', '2026-10-20');
        $this->order($ana, 'paid', '2026-11-30');
        $this->order($caro, 'paid', '2026-10-25');
        $open = $this->order($beto, 'awaiting_payment');
        $this->event($open, $beto, 'packages_complete', 'awaiting_payment', '2026-12-10');
        DB::table('label_scans')->insert([
            ['location' => 'tijuana', 'match_status' => 'matched', 'created_at' => '2026-12-15', 'updated_at' => '2026-12-15'],
            ['location' => 'san_diego', 'match_status' => 'none', 'created_at' => '2026-12-16', 'updated_at' => '2026-12-16'],
            ['location' => 'san_diego', 'match_status' => 'not_customer', 'created_at' => '2026-12-16', 'updated_at' => '2026-12-16'], // dismissed: not counted
        ]);

        $d = $this->actingAs($admin)->getJson('/admin/telemetry')->assertOk()->json('data');

        $oct = collect($d['ai_search'])->firstWhere('month', '2026-10');
        $this->assertSame(['searchers' => 2, 'paid_box' => 1, 'paid_box_after' => 1, 'signups_no_search' => 1, 'signups_no_search_paid' => 1],
            array_intersect_key($oct, array_flip(['searchers', 'paid_box', 'paid_box_after', 'signups_no_search', 'signups_no_search_paid'])), 'the lab account is left out');

        $flow = collect($d['order_flow']['months'])->firstWhere('month', '2026-10');
        $this->assertEquals([2, 8], [$flow['to_invoice_days'], $flow['to_pay_days']]);
        $this->assertSame(1, $d['order_flow']['unpaid']['7_plus']['count'], 'billed 12-10, unpaid on 12-19');

        $rep = collect($d['repeat']['months'])->firstWhere('month', '2026-10');
        $this->assertSame([2, 1], [$rep['first_boxes'], $rep['second_in_90d']]);
        $this->assertSame(['1' => 1, '2' => 1, '3_plus' => 0], $d['repeat']['customers_by_boxes']);

        $week = collect($d['warehouse'])->firstWhere('week', '2026-12-14');
        $this->assertSame([1, 1, 1, 2], [$week['tijuana'], $week['san_diego'], $week['auto'], $week['total']]);

        $this->actingAs(User::factory()->createQuietly(['role' => 'customer']))->getJson('/admin/telemetry')->assertForbidden();
    }
}
