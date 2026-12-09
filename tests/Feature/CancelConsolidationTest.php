<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderBox;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\LiveShoppingTestCase;

/**
 * Undo a consolidation billed by mistake (2026-12-07, order 26SGAQZH billed to the wrong customer): the Stripe invoice is voided,
 * the boxes removed, and the order deleted (box prep's own order, no items) or returned to packages_complete. A paid order is refused.
 */
class CancelConsolidationTest extends LiveShoppingTestCase
{
    public array $stripeCalls = [];
    public string $invoiceStatus = 'open';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_04_29_000007_add_team_to_users.php', '--force' => true]);
        Schema::dropIfExists('box_prep_bills');
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_08_000000_create_box_prep_bills_table.php', '--force' => true]);
        Schema::dropIfExists('order_boxes');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->default('collecting');
            $t->string('order_type')->nullable(); $t->decimal('box_price', 10, 2)->nullable(); $t->string('box_size')->nullable();
            $t->string('stripe_price_id')->nullable(); $t->string('stripe_product_id')->nullable(); $t->string('stripe_invoice_id')->nullable();
            $t->text('payment_link')->nullable(); $t->timestamp('paid_at')->nullable(); $t->date('planned_ship_date')->nullable();
            $t->string('currency')->nullable(); $t->decimal('protection_total', 10, 2)->default(0); $t->json('delivery_address')->nullable(); $t->json('proof_of_purchase_files')->nullable();
            $t->timestamps();
        });
        Schema::create('order_boxes', function (Blueprint $t) {
            $t->id(); $t->foreignId('order_id'); $t->string('stripe_price_id')->nullable(); $t->string('box_name')->nullable();
            $t->decimal('box_price', 10, 2)->nullable(); $t->integer('quantity')->default(1); $t->string('gia_path')->nullable(); $t->timestamps();
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->id(); $t->foreignId('order_id'); $t->string('product_name')->nullable(); $t->timestamps();
        });
        $test = $this;
        $this->app->instance('boxly.stripe', (object) ['invoices' => new class($test) {
            public function __construct(private $t) {}
            public function retrieve($id) { $this->t->stripeCalls[] = "retrieve $id"; return (object) ['id' => $id, 'status' => $this->t->invoiceStatus]; }
            public function voidInvoice($id) { $this->t->stripeCalls[] = "void $id"; return (object) ['id' => $id, 'status' => 'void']; }
            public function delete($id) { $this->t->stripeCalls[] = "delete $id"; return (object) ['id' => $id, 'deleted' => true]; }
        }]);
    }

    private function consolidated(User $customer, bool $withItems = false, array $extra = []): Order
    {
        $order = Order::unguarded(fn () => Order::create(array_merge(['user_id' => $customer->id, 'order_number' => '26SGAQZH', 'status' => 'awaiting_payment',
            'box_price' => 2400, 'box_size' => 'small', 'stripe_price_id' => 'price_x', 'stripe_invoice_id' => 'in_wrong', 'payment_link' => 'https://invoice.stripe.com/x',
            'planned_ship_date' => '2026-12-09'], $extra)));
        OrderBox::unguarded(fn () => OrderBox::create(['order_id' => $order->id, 'stripe_price_id' => 'price_x', 'box_name' => 'Small Box', 'box_price' => 2400]));
        if ($withItems) \DB::table('order_items')->insert(['order_id' => $order->id, 'product_name' => 'Customer jeans']);
        return $order;
    }

    public function test_box_preps_wrong_order_is_voided_and_deleted(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $order = $this->consolidated(User::factory()->createQuietly());
        \App\Models\BoxPrepBill::create(['idempotency_key' => 'suite-k', 'customer_id' => $order->user_id, 'order_id' => $order->id, 'response' => ['success' => true]]);
        $this->actingAs($admin)->postJson("/admin/orders/{$order->id}/cancel-consolidation", ['delete' => true])
            ->assertOk()->assertJsonPath('voided_invoice_id', 'in_wrong')->assertJsonPath('order_status', 'deleted');
        $this->assertSame(0, \App\Models\BoxPrepBill::count(), 'the key is free again: a corrected re-bill runs for real');
        $this->assertSame(['retrieve in_wrong', 'void in_wrong'], $this->stripeCalls, 'the open invoice is voided');
        $this->assertNull(Order::find($order->id), 'the order box prep created is gone');
        $this->assertSame(0, OrderBox::where('order_id', $order->id)->count());
    }

    public function test_an_order_with_customer_items_goes_back_to_packages_complete_even_with_delete(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $order = $this->consolidated(User::factory()->createQuietly(), withItems: true);
        $this->actingAs($admin)->postJson("/admin/orders/{$order->id}/cancel-consolidation", ['delete' => true])
            ->assertOk()->assertJsonPath('order_status', 'packages_complete')->assertJsonPath('order.stripe_invoice_id', null)->assertJsonPath('order.payment_link', null);
        $fresh = $order->fresh();
        $this->assertSame('packages_complete', $fresh->status);
        $this->assertNull($fresh->box_price);
        $this->assertSame(0, OrderBox::where('order_id', $order->id)->count(), 'consolidation boxes removed');
        $this->assertSame(1, \DB::table('order_items')->where('order_id', $order->id)->count(), 'the customer\'s items stay');
    }

    public function test_a_draft_invoice_is_deleted_and_a_paid_order_is_refused(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $this->invoiceStatus = 'draft';
        $draft = $this->consolidated(User::factory()->createQuietly());
        $this->actingAs($admin)->postJson("/admin/orders/{$draft->id}/cancel-consolidation")->assertOk();
        $this->assertContains('delete in_wrong', $this->stripeCalls);

        $this->stripeCalls = [];
        $paid = $this->consolidated(User::factory()->createQuietly(), extra: ['paid_at' => now()]);
        $this->actingAs($admin)->postJson("/admin/orders/{$paid->id}/cancel-consolidation", ['delete' => true])->assertStatus(422);
        $this->assertSame([], $this->stripeCalls, 'nothing touched on a paid order');
        $this->assertNotNull(Order::find($paid->id));

        $this->invoiceStatus = 'paid'; // Stripe says paid though the order does not know yet
        $race = $this->consolidated(User::factory()->createQuietly());
        $this->actingAs($admin)->postJson("/admin/orders/{$race->id}/cancel-consolidation", ['delete' => true])->assertStatus(422);
        $this->assertNotNull(Order::find($race->id));
    }

    public function test_only_admins(): void
    {
        $order = $this->consolidated(User::factory()->createQuietly());
        $this->actingAs(User::factory()->createQuietly())->postJson("/admin/orders/{$order->id}/cancel-consolidation")->assertStatus(403);
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_an_admin_attaches_receipts_to_a_paid_order_and_removes_one(): void
    {
        \Illuminate\Support\Facades\Storage::fake('spaces');
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $order = $this->consolidated(User::factory()->createQuietly(['name' => 'María Fernanda Piña']), extra: ['status' => 'paid', 'paid_at' => now()]);
        $pdf = fn ($n) => \Illuminate\Http\UploadedFile::fake()->createWithContent($n, '%PDF-1.4 receipt');
        $r = $this->actingAs($admin)->post("/admin/orders/{$order->id}/proofs", ['files' => [$pdf('target.pdf'), $pdf('nike.pdf')]], ['Accept' => 'application/json'])->assertOk();
        $files = $r->json('data.proof_of_purchase_files');
        $this->assertSame(['target.pdf', 'nike.pdf'], array_column($files, 'filename'), 'a paid order takes them (the customer upload refuses)');
        $this->assertStringContainsString('/orders/26SGAQZH/proofs/', $files[0]['path']);
        \Illuminate\Support\Facades\Storage::disk('spaces')->assertExists($files[0]['path']);
        $this->actingAs($admin)->post("/admin/orders/{$order->id}/proofs", ['files' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('x.png', 'png')]], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($admin)->deleteJson("/admin/orders/{$order->id}/proofs/0")->assertOk()->assertJsonPath('data.proof_of_purchase_files.0.filename', 'nike.pdf');
        \Illuminate\Support\Facades\Storage::disk('spaces')->assertMissing($files[0]['path']);
        $this->actingAs(User::factory()->createQuietly())->post("/admin/orders/{$order->id}/proofs", ['files' => [$pdf('a.pdf')]], ['Accept' => 'application/json'])->assertStatus(403);
    }

    public function test_a_customer_adds_receipts_at_any_stage_but_removes_only_before_processing(): void
    {
        \Illuminate\Support\Facades\Storage::fake('spaces');
        $me = User::factory()->createQuietly(['name' => 'María Fernanda Piña']);
        $pdf = fn ($n) => \Illuminate\Http\UploadedFile::fake()->createWithContent($n, '%PDF-1.4 receipt');
        $paid = $this->consolidated($me, extra: ['status' => 'paid', 'paid_at' => now()]);
        $this->actingAs($me)->post("/orders/{$paid->id}/proofs", ['files' => [$pdf('tickets.pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.proof_of_purchase_files.0.filename', 'tickets.pdf');
        $this->actingAs($me)->deleteJson("/orders/{$paid->id}/proofs/0")->assertStatus(422);
        $this->assertCount(1, $paid->fresh()->proof_of_purchase_files, 'kept: the order is being processed');
        $open = $this->consolidated($me, extra: ['order_number' => '26OPEN01', 'status' => 'collecting', 'stripe_invoice_id' => null]);
        $this->actingAs($me)->post("/orders/{$open->id}/proofs", ['files' => [$pdf('a.pdf')]], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($me)->deleteJson("/orders/{$open->id}/proofs/0")->assertOk();
        $this->actingAs(User::factory()->createQuietly())->post("/orders/{$paid->id}/proofs", ['files' => [$pdf('x.pdf')]], ['Accept' => 'application/json'])->assertStatus(403);
    }
}
