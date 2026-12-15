<?php

namespace Tests\Feature;

use App\Models\BoxPrepBill;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\LiveShoppingTestCase;

/**
 * Box prep in one shot (2026-12-08): the cases Erick's box prep failed on — Polet's collecting order, Alma billed for Polet's box,
 * a half-done run with no retry — plus the guards (deposit, address, paid orders, idempotency, dry run, Stripe failing).
 */
class BoxPrepBillTest extends LiveShoppingTestCase
{
    public array $calls = [];
    /** null, or the exception Stripe's send fails with (once per value; set again to fail again) */
    public ?\Throwable $failSend = null;
    /** the invoice create times out AFTER Stripe made it (an unknown outcome) — once */
    public bool $createTimesOut = false;
    public string $existingInvoiceStatus = 'open';
    /** the fake Stripe's own invoices: id => [status, items, sent] — remembered per idempotency key like Stripe */
    public array $stripeInvoices = [];
    public array $stripeKeys = [];
    public array $stripeItemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_04_29_000007_add_team_to_users.php', '--force' => true]);
        foreach (['order_boxes', 'order_items', 'orders', 'box_prep_bills'] as $t) Schema::dropIfExists($t);
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->string('tracking_number'); // NOT NULL, no default — as in production
             $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->default('collecting');
            $t->string('order_type')->nullable(); $t->decimal('box_price', 10, 2)->nullable(); $t->string('box_size')->nullable();
            $t->string('stripe_price_id')->nullable(); $t->string('stripe_product_id')->nullable(); $t->string('stripe_invoice_id')->nullable();
            $t->text('payment_link')->nullable(); $t->timestamp('paid_at')->nullable(); $t->date('planned_ship_date')->nullable();
            $t->string('currency')->nullable(); $t->decimal('protection_total', 10, 2)->default(0); $t->json('delivery_address')->nullable();
            $t->timestamp('deposit_paid_at')->nullable(); $t->decimal('amount_paid', 10, 2)->nullable(); $t->decimal('total_weight', 10, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('order_boxes', function (Blueprint $t) {
            $t->id(); $t->foreignId('order_id'); $t->string('box_size'); /* NOT NULL, as in production */ foreach (['stripe_price_id', 'stripe_product_id', 'box_name', 'currency', 'gia_path'] as $c) $t->string($c)->nullable();
            $t->decimal('box_price', 10, 2)->nullable(); $t->integer('quantity')->default(1); foreach (['length', 'width', 'height', 'weight'] as $c) $t->decimal($c, 10, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->id(); $t->foreignId('order_id'); $t->string('product_name')->nullable(); $t->boolean('arrived')->default(false); $t->timestamp('arrived_at')->nullable(); $t->timestamps();
        });
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_08_000000_create_box_prep_bills_table.php', '--force' => true]);
        Mail::fake();
        Queue::fake();
        $test = $this;
        $obj = fn (array $a) => json_decode(json_encode($a));
        $this->app->instance('boxly.stripe', (object) [
            'prices' => new class($test, $obj) { public function __construct(private $t, private $o) {} public function retrieve($id, $opts = []) { $this->t->calls[] = "price $id";
                // Reduced Medium has no `type` metadata in Stripe (2026-12-15)
                if ($id === 'price_reduced_medium') return ($this->o)(['id' => $id, 'unit_amount' => 300000, 'currency' => 'mxn', 'product' => ['id' => 'prod_rm', 'name' => 'Reduced Medium', 'metadata' => []]]);
                return ($this->o)(['id' => $id, 'unit_amount' => 240000, 'currency' => 'mxn', 'product' => ['id' => 'prod_small', 'name' => 'Small Box', 'metadata' => ['type' => 'small']]]); } },
            'invoices' => new class($test, $obj) { public function __construct(private $t, private $o) {}
                public function create($p, $opts = []) {
                    $k = $opts['idempotency_key'] ?? null;
                    $this->t->calls[] = 'invoice create ' . ($k ?? '-');
                    if ($k && isset($this->t->stripeKeys[$k])) return ($this->o)(['id' => $this->t->stripeKeys[$k], 'status' => 'draft']); // Stripe replays the FIRST answer
                    $id = 'in_new_' . (count($this->t->stripeInvoices) + 1);
                    $this->t->stripeInvoices[$id] = ['status' => 'draft', 'items' => 0, 'sent' => 0, 'amount' => 0];
                    if ($k) $this->t->stripeKeys[$k] = $id;
                    if ($this->t->createTimesOut) { $this->t->createTimesOut = false; throw \Stripe\Exception\ApiConnectionException::factory('Request timed out'); }
                    return ($this->o)(['id' => $id, 'status' => 'draft']);
                }
                public function finalizeInvoice($id) { $this->t->calls[] = "finalize $id"; if (isset($this->t->stripeInvoices[$id])) $this->t->stripeInvoices[$id]['status'] = 'open'; return ($this->o)(['id' => $id]); }
                public function sendInvoice($id) {
                    if ($e = $this->t->failSend) { $this->t->failSend = null; throw $e; }
                    $this->t->calls[] = "send $id"; if (isset($this->t->stripeInvoices[$id])) $this->t->stripeInvoices[$id]['sent']++;
                    return ($this->o)(['id' => $id, 'hosted_invoice_url' => "https://invoice.stripe.com/$id", 'amount_due' => $this->t->stripeInvoices[$id]['amount'] ?? 0]);
                }
                public function retrieve($id) { $this->t->calls[] = "retrieve $id"; return ($this->o)(['id' => $id, 'status' => $this->t->stripeInvoices[$id]['status'] ?? $this->t->existingInvoiceStatus, 'hosted_invoice_url' => "https://invoice.stripe.com/$id"]); }
                public function voidInvoice($id) { $this->t->calls[] = "void $id"; if (isset($this->t->stripeInvoices[$id])) $this->t->stripeInvoices[$id]['status'] = 'void'; return ($this->o)(['id' => $id]); }
                public function delete($id) { $this->t->calls[] = "delete $id"; unset($this->t->stripeInvoices[$id]); return ($this->o)(['id' => $id]); } },
            'invoiceItems' => new class($test) { public function __construct(private $t) {} public function create($p, $opts = []) {
                $this->t->calls[] = 'item';
                $k = $opts['idempotency_key'] ?? null;
                if (! $k || ! isset($this->t->stripeItemKeys[$k])) { if ($k) $this->t->stripeItemKeys[$k] = true; if (isset($this->t->stripeInvoices[$p['invoice']])) { $this->t->stripeInvoices[$p['invoice']]['items']++; $this->t->stripeInvoices[$p['invoice']]['amount'] += $p['amount']; } }
                return (object) ['id' => 'ii'];
            } },
        ]);
    }

    private function customer(array $over = []): User
    {
        return User::factory()->createQuietly(array_merge(['name' => 'Polet Mata Flores', 'phone' => '+526641234567', 'stripe_id' => 'cus_polet',
            'street' => 'Av. Revolución', 'exterior_number' => '100', 'colonia' => 'Centro', 'municipio' => 'Tijuana', 'estado' => 'Baja California', 'postal_code' => '22000'], $over));
    }

    private function order(User $u, string $status, array $over = [], int $items = 0, bool $arrived = false): Order
    {
        $o = Order::unguarded(fn () => Order::create(array_merge(['user_id' => $u->id, 'order_number' => strtoupper(substr(md5((string) microtime(true) . rand()), 0, 8)), 'tracking_number' => 'TRK' . rand(100000, 999999), 'status' => $status, 'order_type' => 'shipping',
            'delivery_address' => ['full_address' => 'Calle 1 #2, Tijuana'], 'created_at' => now()->subMinutes(10 - $u->id)], $over)));
        for ($i = 0; $i < $items; $i++) DB::table('order_items')->insert(['order_id' => $o->id, 'product_name' => "Item $i", 'arrived' => $arrived]);
        return $o;
    }

    private function bill(User $admin, User $customer, array $over = [])
    {
        return $this->actingAs($admin)->postJson('/admin/box-prep/bill', array_merge([
            'customer_id' => $customer->id, 'expect' => ['name' => 'Polet Mata'], 'boxes' => [['stripe_price_id' => 'price_small', 'length' => 42, 'width' => 27, 'height' => 32, 'weight' => 6.5]],
            'ship_date' => '2026-12-10', 'idempotency_key' => "suite-plan-1-cust-{$customer->id}",
        ], $over));
    }

    private function admin(): User { return User::factory()->createQuietly(['role' => 'admin']); }

    public function test_a_customer_still_building_in_the_app_gets_a_fresh_order_and_the_collecting_one_is_untouched(): void
    {
        $polet = $this->customer();
        $building = $this->order($polet, 'collecting', [], items: 29);
        $r = $this->bill($this->admin(), $polet)->assertOk()->assertJsonPath('order', 'fresh')->assertJsonPath('total', 2400)->assertJsonPath('invoice_total', 2400)
            ->assertJsonPath('jesus.name', 'Polet Mata Flores')->assertJsonPath('jesus.phone', '+526641234567')->assertJsonPath('jesus.boxes.0.length', 42);
        $this->assertContains('collecting_order_untouched', $r->json('warnings'));
        $this->assertSame('collecting', $building->fresh()->status);
        $this->assertSame(29, DB::table('order_items')->where('order_id', $building->id)->count());
        $new = Order::where('order_number', $r->json('order_number'))->first();
        $this->assertSame('awaiting_payment', $new->status);
        $this->assertNotEmpty($new->tracking_number, 'a fresh order gets its tracking number (required in production)');
        $this->assertSame($r->json('invoice_id'), $new->stripe_invoice_id);
        $this->assertStringContainsString('Av. Revolución', $r->json('jesus.address'));
        Mail::assertQueued(\App\Mail\OrderConsolidatedInvoice::class, 1);
    }

    public function test_the_wrong_customer_is_refused_before_anything_happens(): void
    {
        $alma = $this->customer(['name' => 'Alma Pauleth Castro Acosta', 'phone' => '+526649999999', 'stripe_id' => 'cus_alma']);
        $this->order($alma, 'packages_complete', [], items: 1, arrived: true);
        $this->bill($this->admin(), $alma, ['expect' => ['name' => 'Polet Mata Flores']])->assertStatus(409)->assertJsonPath('code', 'wrong_customer');
        $this->assertSame([], $this->calls, 'not even a Stripe read');
        $this->assertSame(0, BoxPrepBill::count());
        Mail::assertNothingQueued();
        $this->bill($this->admin(), $alma, ['expect' => ['phone' => '664 999 9999']])->assertOk(); // the same phone written another way matches
    }

    public function test_one_open_order_is_reused_and_its_items_marked_arrived(): void
    {
        $polet = $this->customer();
        $o = $this->order($polet, 'awaiting_packages', [], items: 3, arrived: false);
        $r = $this->bill($this->admin(), $polet)->assertOk()->assertJsonPath('order', 'reuse')->assertJsonPath('order_number', $o->order_number)->assertJsonPath('items_marked_arrived', 3);
        $this->assertContains('items_not_yet_arrived', $r->json('warnings'));
        $this->assertSame(0, DB::table('order_items')->where('order_id', $o->id)->where('arrived', false)->count());
        $this->assertSame('awaiting_payment', $o->fresh()->status);
    }

    public function test_two_open_orders_are_merged_into_the_oldest(): void
    {
        $polet = $this->customer();
        $old = $this->order($polet, 'packages_complete', ['created_at' => now()->subDays(3)], items: 2, arrived: true);
        $new = $this->order($polet, 'awaiting_packages', ['created_at' => now()->subDay()], items: 1, arrived: true);
        $shipped = $this->order($polet, 'shipped', [], items: 1, arrived: true);
        $this->bill($this->admin(), $polet)->assertOk()->assertJsonPath('order', 'merge')->assertJsonPath('order_number', $old->order_number)->assertJsonPath('merged_from.0', $new->order_number);
        $this->assertSame(3, DB::table('order_items')->where('order_id', $old->id)->count());
        $this->assertNull(Order::find($new->id));
        $this->assertSame('shipped', $shipped->fresh()->status, 'a shipped order is never touched');
    }

    public function test_the_same_key_never_bills_twice(): void
    {
        $polet = $this->customer();
        $admin = $this->admin();
        $first = $this->bill($admin, $polet)->assertOk()->json();
        $creates = count(array_filter($this->calls, fn ($c) => str_starts_with($c, 'invoice create')));
        $again = $this->bill($admin, $polet)->assertOk()->assertJsonPath('idempotent_replay', true)->json();
        $this->assertSame($first['invoice_id'], $again['invoice_id']);
        $this->assertSame($creates, count(array_filter($this->calls, fn ($c) => str_starts_with($c, 'invoice create'))), 'no second invoice');
        Mail::assertQueued(\App\Mail\OrderConsolidatedInvoice::class, 1);
        $this->assertStringContainsString('boxprep:suite-plan-1-cust-', implode(' ', $this->calls), 'the key reaches Stripe too');
    }

    public function test_an_unpaid_invoice_is_refused_unless_replace_invoice(): void
    {
        $polet = $this->customer();
        $o = $this->order($polet, 'awaiting_payment', ['stripe_invoice_id' => 'in_old', 'box_price' => 2400], items: 1, arrived: true);
        $this->bill($this->admin(), $polet)->assertStatus(422)->assertJsonPath('code', 'open_invoice_exists')
            ->assertJsonPath('data.order_number', $o->order_number)->assertJsonPath('data.order_id', $o->id)->assertJsonPath('data.invoice_id', 'in_old');
        $this->bill($this->admin(), $polet, ['replace_invoice' => true, 'idempotency_key' => 'k2'])->assertOk()->assertJsonPath('order', 'replace_invoice');
        $this->assertContains('void in_old', $this->calls);
        $this->assertNotSame('in_old', $o->fresh()->stripe_invoice_id);
    }

    public function test_a_paid_deposit_and_a_missing_address_are_refused(): void
    {
        $dep = $this->customer(['name' => 'Polet Mata Flores']);
        $this->order($dep, 'packages_complete', ['deposit_paid_at' => now(), 'amount_paid' => 1200], items: 1, arrived: true);
        $this->bill($this->admin(), $dep)->assertStatus(422)->assertJsonPath('code', 'deposit_paid')->assertJsonStructure(['data' => ['order_id', 'order_number']]);

        $noAddr = $this->customer(['street' => null, 'exterior_number' => null, 'colonia' => null, 'municipio' => null, 'estado' => null, 'postal_code' => null]);
        $this->bill($this->admin(), $noAddr, ['idempotency_key' => 'k3', 'dry_run' => true])->assertStatus(422)->assertJsonPath('code', 'no_shipping_address');
        // a refusal is never stored under the key: the same key, once the address is given, bills for real
        $this->bill($this->admin(), $noAddr, ['idempotency_key' => 'k4'])->assertStatus(422)->assertJsonPath('code', 'no_shipping_address');
        $this->bill($this->admin(), $noAddr, ['idempotency_key' => 'k4', 'delivery_address' => ['full_address' => 'Calle 5, Rosarito']])->assertOk()
            ->assertJsonPath('jesus.address', 'Calle 5, Rosarito')->assertJsonPath('idempotent_replay', false);
    }

    public function test_dry_run_writes_nothing_and_bills_nothing(): void
    {
        $polet = $this->customer();
        $o = $this->order($polet, 'awaiting_packages', [], items: 2, arrived: false);
        $r = $this->bill($this->admin(), $polet, ['dry_run' => true, 'idempotency_key' => null])->assertOk()->assertJsonPath('dry_run', true)->assertJsonPath('plan.order', 'reuse')
            ->assertJsonPath('plan.total', 2400)->assertJsonCount(2, 'plan.not_yet_arrived');
        $this->assertSame('awaiting_packages', $o->fresh()->status);
        $this->assertSame(2, DB::table('order_items')->where('order_id', $o->id)->where('arrived', false)->count());
        $this->assertEmpty(array_filter($this->calls, fn ($c) => ! str_starts_with($c, 'price')), 'only price reads');
        $this->assertSame(0, BoxPrepBill::count());
        Mail::assertNothingQueued();
    }

    public function test_stripe_failing_leaves_nothing_half_done(): void
    {
        $polet = $this->customer();
        $o = $this->order($polet, 'awaiting_packages', [], items: 2, arrived: false);
        $other = $this->order($polet, 'packages_complete', [], items: 1, arrived: true);
        $this->failSend = \Stripe\Exception\InvalidRequestException::factory('Invoice cannot be sent', 400);
        $this->bill($this->admin(), $polet)->assertStatus(500)->assertJsonPath('code', 'billing_failed');
        $this->assertSame('awaiting_packages', $o->fresh()->status, 'status not moved');
        $this->assertNotNull(Order::find($other->id), 'nothing merged');
        $this->assertSame(2, DB::table('order_items')->where('order_id', $o->id)->where('arrived', false)->count(), 'nothing marked arrived');
        $this->assertSame(0, BoxPrepBill::count());
        $this->assertTrue(collect($this->calls)->contains(fn ($c) => str_starts_with($c, 'void in_new')), 'the half-made invoice is voided');
                $this->bill($this->admin(), $polet)->assertOk()->assertJsonPath('idempotent_replay', false); // a clean retry with the same key works…
        // …on a NEW Stripe key: the first one would replay the invoice that was just voided
        $creates = array_values(array_filter($this->calls, fn ($c) => str_starts_with($c, 'invoice create')));
        $this->assertStringEndsWith(":invoice", $creates[0]);
        $this->assertStringEndsWith(":r1:invoice", $creates[1]);
    }

    public function test_admin_only_and_expect_required(): void
    {
        $polet = $this->customer();
        $this->actingAs(User::factory()->createQuietly())->postJson('/admin/box-prep/bill', ['customer_id' => $polet->id])->assertStatus(403);
        $this->bill($this->admin(), $polet, ['expect' => ['name' => '']])->assertStatus(422);
    }

    // THE EXISTING CONSOLIDATE ENDPOINT, now on BoxInvoicer: same result, invoice last
    public function test_consolidate_still_bills_through_the_shared_invoicer(): void
    {
        $polet = $this->customer();
        $o = $this->order($polet, 'packages_complete', [], items: 1, arrived: true);
        $admin = $this->admin();
        $r = $this->actingAs($admin)->postJson("/admin/orders/{$o->id}/consolidate", ['boxes' => [['stripe_price_id' => 'price_small', 'weight' => 5]], 'planned_ship_date' => '2026-12-10'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.total_box_price', 2400);
        $fresh = $o->fresh();
        $this->assertSame('awaiting_payment', $fresh->status);
        $this->assertNotNull($fresh->stripe_invoice_id);
        $this->assertSame(1, $fresh->boxes()->count());
        Mail::assertQueued(\App\Mail\OrderConsolidatedInvoice::class, 1);
        // re-consolidating voids the previous invoice
        $first = $fresh->stripe_invoice_id;
        $this->actingAs($admin)->postJson("/admin/orders/{$o->id}/consolidate", ['boxes' => [['stripe_price_id' => 'price_small'], ['stripe_price_id' => 'price_small']], 'planned_ship_date' => '2026-12-10'])->assertOk();
        $this->assertContains("void $first", $this->calls);
        $this->assertSame(2, $o->fresh()->boxes()->count());
    }

    public function test_consolidate_with_stripe_failing_changes_nothing(): void
    {
        $polet = $this->customer();
        $o = $this->order($polet, 'packages_complete', [], items: 1, arrived: true);
        $this->failSend = \Stripe\Exception\InvalidRequestException::factory('Invoice cannot be sent', 400);
        $this->actingAs($this->admin())->postJson("/admin/orders/{$o->id}/consolidate", ['boxes' => [['stripe_price_id' => 'price_small']], 'planned_ship_date' => '2026-12-10'])->assertStatus(500);
        $this->assertSame('packages_complete', $o->fresh()->status);
        $this->assertSame(0, $o->fresh()->boxes()->count());
        Mail::assertNothingQueued();
    }

    // THE GUARD STOPS A DIFFERENT PERSON, NOT A MISSPELLING (Erick's real week, Henry 2026-12-08)
    public function test_erick_typos_match_and_a_different_person_does_not(): void
    {
        $m = fn (string $name, string $written, string $email = 'x@y.com') => \App\Http\Controllers\AdminBoxPrepController::expectMatches(
            new User(['name' => $name, 'email' => $email, 'phone' => '+520000000000']), ['name' => $written]);
        $this->assertTrue($m('Arely Peñaloza', 'Areli Peñalazo'));
        $this->assertTrue($m('Polet Mata Flores', 'Paulette Mataflores'));
        $this->assertTrue($m('Yesenia Velázquez', 'Llesenia Belasquez'));
        $this->assertTrue($m('Guadalupe Ley Velasco', 'Guadalupe Ley'));
        $this->assertTrue($m('Maria Lopez', 'María Sánchez López', 'mariasanchezlopez@gmail.com'));
        $this->assertTrue($m('Polet Mata Flores', 'Polet'));
        $this->assertFalse($m('Alma Pauleth Castro Acosta', 'Paulette Mataflores'), 'Alma is not Paulette/Polet');
        $this->assertFalse($m('Alma Pauleth Castro Acosta', 'Polet Mata Flores'));
        $this->assertFalse($m('Maria Lopez', 'Mario Lopez'), 'Maria and Mario are two people (a/o)');
        $this->assertFalse($m('Jose Perez', 'Juan Perez'));
        $this->assertFalse($m('Maria Lopez', 'Maria Gonzalez'), 'a different surname');
    }

    public function test_an_unknown_stripe_outcome_is_continued_never_duplicated(): void
    {
        // Stripe MADE the invoice but the answer timed out: Boxly cannot void what it never saw. The retry (same key) must pick up
        // Stripe's own invoice — never create a second live one (Neon's review, 2026-12-09)
        $polet = $this->customer();
        $this->order($polet, 'packages_complete', [], items: 1, arrived: true);
        $this->createTimesOut = true;
        $this->bill($this->admin(), $polet)->assertStatus(500)->assertJsonPath('code', 'billing_failed');
        $this->assertCount(1, $this->stripeInvoices, 'Stripe has one (draft) invoice');
        $this->assertSame([], array_filter($this->calls, fn ($c) => str_starts_with($c, 'void')), 'nothing voided: the outcome was unknown');
        $this->bill($this->admin(), $polet)->assertOk()->assertJsonPath('idempotent_replay', false);
        $live = array_filter($this->stripeInvoices, fn ($i) => $i['status'] !== 'void');
        $this->assertCount(1, $this->stripeInvoices, 'still exactly ONE invoice at Stripe');
        $this->assertSame(['status' => 'open', 'items' => 1, 'sent' => 1], array_diff_key(reset($live), ['amount' => 1]), 'finished and sent once');
        $creates = array_values(array_filter($this->calls, fn ($c) => str_starts_with($c, 'invoice create')));
        $this->assertSame($creates[0], $creates[1], 'the retry used the SAME Stripe key');
    }

    public function test_a_send_that_times_out_after_finalizing_is_sent_on_retry_not_rebilled(): void
    {
        $polet = $this->customer();
        $this->order($polet, 'packages_complete', [], items: 1, arrived: true);
        $this->failSend = \Stripe\Exception\ApiConnectionException::factory('Connection reset'); // finalized, then the send's answer is lost
        $this->bill($this->admin(), $polet)->assertStatus(500);
        $this->assertSame('open', reset($this->stripeInvoices)['status'], 'left as Stripe has it, not voided');
        $this->bill($this->admin(), $polet)->assertOk();
        $this->assertCount(1, $this->stripeInvoices);
        $this->assertSame(['status' => 'open', 'items' => 1, 'sent' => 1], array_diff_key(reset($this->stripeInvoices), ['amount' => 1]), 'not finalized twice, no duplicate lines');
    }

    public function test_total_box_weight_is_the_same_from_loaded_boxes_and_from_the_query(): void
    {
        $o = $this->order($this->customer(), 'awaiting_payment');
        foreach ([6.5, null, 3.25] as $w) DB::table('order_boxes')->insert(['order_id' => $o->id, 'box_size' => 'small', 'box_price' => 2400, 'weight' => $w]);
        $this->assertSame(9.75, Order::find($o->id)->total_box_weight, 'by query');
        $this->assertSame(9.75, Order::with('boxes')->find($o->id)->total_box_weight, 'from the loaded boxes (no query)');
        $empty = $this->order($this->customer(['phone' => '+526640000001']), 'awaiting_payment');
        $this->assertNull(Order::with('boxes')->find($empty->id)->total_box_weight);
    }

    public function test_a_box_product_without_a_type_is_billed_by_its_name(): void
    {
        // plan #17 box 3 (2026-12-15): a Reduced Medium failed with "box_size cannot be null"
        $admin = $this->admin();
        $c = $this->customer();
        $this->order($c, 'awaiting_packages', [], items: 1, arrived: true);
        $this->bill($admin, $c, ['boxes' => [['stripe_price_id' => 'price_reduced_medium', 'length' => 42, 'width' => 52, 'height' => 30, 'weight' => 8]]])->assertOk();
        $this->assertSame('reduced-medium', DB::table('order_boxes')->value('box_size'));
        $this->assertSame('Reduced Medium', DB::table('order_boxes')->value('box_name'));
        $this->assertSame('extra-large', \App\Services\BoxInvoicer::boxSize((object) ['name' => 'Extra Large Box', 'metadata' => (object) []]));
    }
}
