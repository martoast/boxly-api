<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\LiveShoppingTestCase;

/** The admin "Pago Pendiente" filter (2026-12-09): in SQL, paged, and the same rule the page used to apply in the browser. */
class AdminPendingPaymentTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_04_29_000007_add_team_to_users.php', '--force' => true]);
        foreach (['order_boxes', 'order_items', 'orders'] as $t) Schema::dropIfExists($t);
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->default('collecting');
            $t->string('order_type')->nullable(); $t->string('tracking_number')->nullable(); $t->decimal('box_price', 10, 2)->nullable();
            $t->decimal('amount_paid', 10, 2)->nullable(); $t->timestamp('paid_at')->nullable(); $t->timestamps();
        });
        Schema::create('order_boxes', function (Blueprint $t) { $t->id(); $t->foreignId('order_id'); $t->decimal('box_price', 10, 2)->nullable(); $t->timestamps(); });
        Schema::create('order_items', function (Blueprint $t) { $t->id(); $t->foreignId('order_id'); $t->string('product_name')->nullable(); $t->timestamps(); });
    }

    private function order(User $u, string $n, array $o = [], array $boxes = []): Order
    {
        $order = Order::unguarded(fn () => Order::create(['user_id' => $u->id, 'order_number' => $n, 'status' => 'awaiting_payment'] + $o));
        foreach ($boxes as $p) DB::table('order_boxes')->insert(['order_id' => $order->id, 'box_price' => $p]);
        return $order;
    }

    public function test_pending_payment_is_filtered_in_the_database_and_pages(): void
    {
        $c = User::factory()->createQuietly(['role' => 'customer']);
        $this->order($c, 'OWES-BOXES', ['amount_paid' => 500], [1200, 800]);  // 2000 − 500
        $this->order($c, 'OWES-LEGACY', ['box_price' => 1200]);              // no boxes: box_price
        $this->order($c, 'PAID-FLAG', ['paid_at' => now()], [2400]);          // marked paid: never owes
        $this->order($c, 'PAID-FULL', ['amount_paid' => 2400], [2400]);       // paid in full
        $this->order($c, 'NO-PRICE');                                         // no price yet
        $this->order($c, 'BOXES-WIN', ['box_price' => 9999, 'amount_paid' => 1000], [1000]); // boxes beat the legacy price: paid
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $r = $this->actingAs($admin)->getJson('/admin/orders?pending_payment=1&per_page=1')->assertOk();
        $this->assertSame(2, $r->json('data.total'), 'counted in SQL');
        $this->assertCount(1, $r->json('data.data'), 'and paged');
        $all = $this->actingAs($admin)->getJson('/admin/orders?pending_payment=1&per_page=50')->json('data.data');
        $this->assertEqualsCanonicalizing(['OWES-BOXES', 'OWES-LEGACY'], array_column($all, 'order_number'));
        $this->assertSame(6, $this->actingAs($admin)->getJson('/admin/orders?per_page=50')->json('data.total'), 'without the filter: all');
    }

    public function test_responses_carry_server_timing(): void
    {
        $h = $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->getJson('/admin/orders?pending_payment=1')->assertOk()->headers->get('Server-Timing');
        $this->assertMatchesRegularExpression('/^app;dur=[\d.]+, db;dur=[\d.]+, q;desc="\d+ queries"$/', (string) $h);
    }
}
