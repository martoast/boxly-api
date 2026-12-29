<?php

namespace Tests\Feature;

use App\Mail\BoxHoldMail;
use App\Models\Order;
use App\Models\OrderBox;
use App\Models\OrderBoxHold;
use App\Models\OrderBoxPhoto;
use App\Models\OrderBoxPhotoUpdate;
use App\Models\User;
use App\Services\BoxPhotoImages;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\LiveShoppingTestCase;

/**
 * Box content photos (2026-12-29): what went into each box, kept right through every change of the order, and who sees it.
 *
 *   vendor/bin/phpunit tests/Feature/BoxPhotoTest.php
 */
class BoxPhotoTest extends LiveShoppingTestCase
{
    private User $admin;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_04_29_000007_add_team_to_users', '2026_04_30_000000_create_personal_access_tokens_table', '2026_10_09_000000_add_warehouse_locations'] as $m) {
            if ($m === '2026_10_09_000000_add_warehouse_locations') { // it also changes label_scans
                $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_07_000000_create_label_scans_table.php', '--force' => true]);
            }
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}.php", '--force' => true]);
        }
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->string('tracking_number'); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->default('collecting');
            $t->string('order_type')->nullable(); $t->decimal('box_price', 10, 2)->nullable(); $t->string('box_size')->nullable();
            $t->string('stripe_price_id')->nullable(); $t->string('stripe_product_id')->nullable(); $t->string('stripe_invoice_id')->nullable();
            $t->text('payment_link')->nullable(); $t->timestamp('paid_at')->nullable(); $t->date('planned_ship_date')->nullable();
            $t->string('currency')->nullable(); $t->decimal('protection_total', 10, 2)->default(0); $t->json('delivery_address')->nullable(); $t->boolean('is_rural')->default(false);
            $t->timestamp('deposit_paid_at')->nullable(); $t->decimal('amount_paid', 10, 2)->nullable(); $t->decimal('total_weight', 10, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('order_boxes', function (Blueprint $t) {
            $t->id(); $t->foreignId('order_id'); $t->string('box_size');
            foreach (['stripe_price_id', 'stripe_product_id', 'box_name', 'currency', 'gia_path', 'gia_url', 'guia_number'] as $c) $t->string($c)->nullable();
            $t->decimal('box_price', 10, 2)->nullable(); $t->integer('quantity')->default(1); $t->boolean('has_protection')->default(false); $t->decimal('protection_price', 10, 2)->nullable();
            foreach (['length', 'width', 'height', 'weight', 'shipping_cost'] as $c) $t->decimal($c, 10, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->id(); $t->foreignId('order_id'); $t->string('product_name')->nullable(); $t->boolean('arrived')->default(false); $t->timestamp('arrived_at')->nullable(); $t->timestamps();
        });
        foreach (['2026_12_08_000000_create_box_prep_bills_table', '2026_12_29_010000_create_order_box_photos_table'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}.php", '--force' => true]);
        }
        Mail::fake();
        Queue::fake();
        Storage::fake('spaces');
        config(['cashier.secret' => 'sk_test_none', 'app.frontend_url' => 'https://boxly.test']);
        $names = ['price_large' => 'Large Box', 'price_medium' => 'Medium Box', 'price_small' => 'Small Box'];
        $this->app->instance('boxly.stripe', (object) [
            'prices' => new class($names) { public function __construct(private $names) {} public function retrieve($id, $o = []) {
                return json_decode(json_encode(['id' => $id, 'unit_amount' => 240000, 'currency' => 'mxn', 'product' => ['id' => "prod_{$id}", 'name' => $this->names[$id], 'metadata' => ['type' => substr($id, 6)]]])); } },
            'invoices' => new class { public function retrieve($id) { return (object) ['id' => $id, 'status' => 'open']; } public function voidInvoice($id) {} },
        ]);
        $this->admin = User::factory()->createQuietly(['role' => 'admin', 'name' => 'Erick']);
        Carbon::setTestNow(Carbon::parse('2026-12-30 01:00:00', 'UTC')); // 5 p.m. of the 29th in Tijuana
        \Carbon\CarbonImmutable::setTestNow('2026-12-30 01:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- helpers ----------------------------------------------------------------------------------

    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';

    private const BOX = ['Large' => [66, 40, 38], 'Medium' => [50, 40, 30], 'Small' => [42, 27, 32]];

    private function later(int $minutes): void
    {
        Carbon::setTestNow(now()->addMinutes($minutes));
        \Carbon\CarbonImmutable::setTestNow(now());
    }

    private function customer(string $name = 'Ana López', array $over = []): User
    {
        return User::factory()->createQuietly($over + ['name' => $name, 'phone' => '+5266412345' . str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT)]);
    }

    /** @param array $boxes "Large", "Large*3" or "Large@20" (kg) */
    private function order(User $u, array $boxes = ['Large'], array $over = []): Order
    {
        $o = Order::unguarded(fn () => Order::create($over + ['user_id' => $u->id, 'order_number' => '26TEST' . str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'tracking_number' => "TRK{$this->n}",
            'status' => 'awaiting_payment', 'order_type' => 'shipping', 'planned_ship_date' => '2026-12-29', 'delivery_address' => ['full_address' => 'Calle 1, Tijuana']]));
        foreach ($boxes as $b) {
            preg_match('/^(\w+)(?:\*(\d+))?(?:@(\d+))?$/', $b, $m);
            [$l, $w, $h] = self::BOX[$m[1]];
            OrderBox::create(['order_id' => $o->id, 'box_size' => strtolower($m[1]), 'box_name' => "{$m[1]} Box", 'box_price' => 2400, 'stripe_price_id' => 'price_' . strtolower($m[1]), 'quantity' => (int) (($m[2] ?? '') ?: 1),
                'length' => $l, 'width' => $w, 'height' => $h, 'weight' => $m[3] ?? null]);
        }

        return $o;
    }

    private function send(Order|int $order, array $over = [], ?User $as = null, string $prefix = 'admin')
    {
        return $this->actingAs($as ?? $this->admin)->post("/{$prefix}/orders/" . (is_int($order) ? $order : $order->id) . '/box-photos',
            $over + ['file' => UploadedFile::fake()->createWithContent('a.jpg', base64_decode(self::JPEG)), 'client_id' => 'c' . ++$this->n], ['Accept' => 'application/json']);
    }

    private function photo(Order $order, ?int $box = null, array $over = []): OrderBoxPhoto
    {
        return OrderBoxPhoto::find($this->send($order, ($box ? ['box_number' => $box] : []) + $over)->assertStatus(201)->json('photo.id'));
    }

    private function bill(Order $o, array $boxes)
    {
        return $this->actingAs($this->admin)->postJson("/admin/orders/{$o->id}/consolidate", ['payment_method' => 'manual_transfer', 'planned_ship_date' => '2026-12-29', 'boxes' => array_map(function ($b) {
            [$name, $kg] = array_pad(explode('@', $b), 2, null);
            [$l, $w, $h] = self::BOX[$name];

            return ['stripe_price_id' => 'price_' . strtolower($name), 'length' => $l, 'width' => $w, 'height' => $h, 'weight' => $kg];
        }, $boxes)])->assertOk();
    }

    private function detail(Order|int $o, string $q = ''): array
    {
        return $this->actingAs($this->admin)->getJson('/admin/orders/' . (is_int($o) ? $o : $o->id) . "/box-photos{$q}")->assertOk()->json();
    }

    private function updates(string $since = '2026-12-29T00:00:00Z', ?string $until = null): array
    {
        return $this->actingAs($this->admin)->getJson('/box-photos/updates?' . http_build_query(array_filter(['since' => $since, 'until' => $until])))->assertOk()->json('data.updates');
    }

    private function told(Order $o, int $box, OrderBoxPhoto $p, array $over = [])
    {
        return $this->actingAs($this->admin)->postJson('/box-photos/updates/told', $over + ['order_id' => $o->id, 'box_number' => $box, 'photo_id' => $p->id, 'channel' => 'whatsapp', 'message_id' => "wa{$p->id}", 'sent_at' => '2026-12-30T01:32:00Z']);
    }

    private function staff(string $team): User
    {
        if (DB::getDriverName() === 'sqlite') DB::statement('PRAGMA ignore_check_constraints = ON'); // the test table's role predates 'employee'

        return User::factory()->createQuietly(['role' => 'employee', 'team' => $team, 'name' => 'Mau']);
    }

    // ---- saving -----------------------------------------------------------------------------------

    public function test_one_box_is_never_asked_and_the_photo_keeps_its_box_and_who(): void
    {
        $o = $this->order($this->customer(), ['Large@20']);
        $r = $this->send($o, ['taken_at' => '2026-12-29T16:40:00-08:00', 'note' => 'tenis', 'source' => 'pal', 'uploaded_by_name' => 'Erick T.'])->assertStatus(201)
            ->assertJsonPath('photo.box_number', 1)->assertJsonPath('photo.box_label', 'Large 66x40x38')->assertJsonPath('photo.by', 'Erick T.')->assertJsonPath('photo.taken_at', '2026-12-30T00:40:00+00:00')
            ->assertJsonPath('photo.time_label', 'Tomada')->assertJsonPath('message', "Foto guardada: Caja 1 (Large 66x40x38) de la orden {$o->order_number}, Ana López." . (extension_loaded('imagick') ? '' : ' No se pudo hacer la copia para verla en pantalla; el original está guardado.'));
        $p = OrderBoxPhoto::find($r->json('photo.id'));
        $this->assertSame(['name' => 'Large', 'sides' => [66, 40, 38], 'weight' => 20, 'total' => 1], $p->box);
        $this->assertSame(base64_decode(self::JPEG), Storage::disk('spaces')->get($p->path), 'the original is kept byte for byte');
        $this->assertSame('private', Storage::disk('spaces')->getVisibility($p->path));
        $this->assertStringContainsString('expiration=' . now()->addMinutes(30)->getTimestamp(), $r->json('photo.original_url'), 'a signed link that ends');
        // no time from the phone: the time it was received, called that
        $this->send($o)->assertJsonPath('photo.taken_at', null)->assertJsonPath('photo.time_label', 'Recibida');
        // no zone: Tijuana's clock. In the future: the phone's date is wrong, unknown
        $this->send($o, ['taken_at' => '2026-12-29 16:50:00'])->assertJsonPath('photo.taken_at', '2026-12-30T00:50:00+00:00');
        $this->send($o, ['taken_at' => '2027-05-01T10:00:00Z'])->assertJsonPath('photo.taken_at', null);
    }

    public function test_boxes_are_counted_by_unit_and_a_wrong_number_says_how_many_there_are(): void
    {
        $o = $this->order($this->customer(), ['Large*2', 'Small']);
        $this->send($o, ['box_number' => 2])->assertJsonPath('photo.box_label', 'Large 66x40x38');
        $this->send($o, ['box_number' => 3])->assertJsonPath('photo.box_label', 'Small 42x27x32');
        $r = $this->send($o, ['box_number' => 5])->assertStatus(422)->assertJsonPath('code', 'box_not_found')->assertJsonPath('boxes_total', 3);
        $this->assertStringContainsString('tiene 3 cajas y no hay Caja 5: Caja 1, Large 66x40x38; Caja 2,', $r->json('message'));
        $this->assertSame(2, OrderBoxPhoto::count());
        $this->assertCount(2, array_filter(Storage::disk('spaces')->allFiles(), fn ($f) => str_contains($f, 'original')), 'refused before anything was stored');
        // without a number: kept, and it says what is missing
        $this->assertStringContainsString('La orden tiene 3 cajas: di en cuál va.', $this->send($o)->assertStatus(201)->assertJsonPath('photo.box_number', null)->json('message'));
        $d = $this->detail($o);
        $this->assertSame([0, 1, 1], array_map(fn ($b) => count($b['photos']), $d['boxes']));
        $this->assertCount(1, $d['unassigned']);
        $o->update(['planned_ship_date' => '2026-12-29']);
        $this->assertStringContainsString('box-photos/', $this->getJson('/admin/box-photos/day')->json('orders.0.unassigned_thumb'), 'an order without boxes yet has its picture in the list too');
    }

    public function test_the_same_client_id_never_saves_twice_and_never_moves_or_restores(): void
    {
        $ana = $this->customer();
        $o = $this->order($ana, ['Large', 'Small']);
        $other = $this->order($this->customer('Beto'));
        $id = $this->send($o, ['client_id' => 'x', 'box_number' => 1])->assertStatus(201)->json('photo.id');
        $this->send($o, ['client_id' => 'x', 'box_number' => 1])->assertStatus(200)->assertJsonPath('photo.id', $id)->assertJsonPath('already', true)->assertJsonPath('different_file', false);
        $this->actingAs($this->admin)->patchJson("/admin/box-photos/{$id}", ['order_id' => $other->id])->assertOk();
        $this->actingAs($this->admin)->deleteJson("/admin/box-photos/{$id}")->assertOk();
        $r = $this->send($o, ['client_id' => 'x', 'box_number' => 2])->assertStatus(200)->assertJsonPath('photo.order_id', $other->id)->assertJsonPath('photo.deleted', true);
        $this->assertStringContainsString("{$other->order_number}, Beto, borrada", $r->json('message'));
        $this->assertSame(1, OrderBoxPhoto::withTrashed()->count());
        $this->assertStringContainsString('NO se guardó', $this->send($o, ['client_id' => 'x', 'file' => UploadedFile::fake()->createWithContent('b.jpg', base64_decode(self::JPEG) . 'x')])->assertJsonPath('different_file', true)->json('message'));
    }

    public function test_two_uploads_of_one_photo_at_once_save_it_once(): void
    {
        $o = $this->order($this->customer());
        // the other upload gets in after this one looked for the id and before it saves
        $this->app->instance(BoxPhotoImages::class, new class($o->id) extends BoxPhotoImages {
            public function __construct(private int $order) {}
            public function copies(string $file, string $mime, ?string $preview = null): array
            {
                DB::table('order_box_photos')->insert(['order_id' => $this->order, 'box_number' => 1, 'path' => 'box-photos/first', 'mime' => $mime, 'size' => 1, 'sha256' => hash_file('sha256', $file), 'client_id' => 'race', 'created_at' => now()]);

                return ['width' => 8, 'height' => 8, 'thumb' => 'x', 'display' => 'x'];
            }
        });
        $this->send($o, ['client_id' => 'race'])->assertStatus(200)->assertJsonPath('already', true)->assertJsonPath('photo.client_id', 'race');
        $this->assertSame(1, OrderBoxPhoto::count());
        $this->assertSame([], Storage::disk('spaces')->allFiles('box-photos'), 'the second one left no files behind');
    }

    public function test_what_is_not_a_photo_is_refused_in_plain_words(): void
    {
        $o = $this->order($this->customer());
        $file = fn (string $bytes, string $name = 'a.jpg') => ['file' => UploadedFile::fake()->createWithContent($name, $bytes)];
        $this->assertStringContainsString('no videos', $this->send($o, $file("\0\0\0\x18ftypqt  \0\0\0\0qt  mp42", 'IMG_1.jpg'))->assertStatus(422)->assertJsonPath('code', 'video')->json('message'));
        $this->send($o, $file('%PDF-1.4'))->assertStatus(422)->assertJsonPath('code', 'not_a_photo');
        $this->send($o, ['file' => null])->assertStatus(422)->assertJsonPath('code', 'file_missing');
        $this->send($o, ['client_id' => ''])->assertStatus(422);
        $this->send($o, $file(base64_decode(self::JPEG) . str_repeat('0', 25 * 1024 * 1024)))->assertStatus(422)->assertJsonPath('code', 'too_big');
        $this->send(9999)->assertStatus(404)->assertJsonPath('code', 'order_not_found');
        $this->assertSame(0, OrderBoxPhoto::count());
    }

    public function test_when_the_storage_fails_nothing_is_said_to_be_saved(): void
    {
        $o = $this->order($this->customer());
        Storage::shouldReceive('disk->put')->andReturn(false); // the disk does not throw: it answers false
        $this->send($o)->assertStatus(500)->assertJsonPath('code', 'not_saved');
        $this->assertSame(0, OrderBoxPhoto::count());
    }

    /** As an iPhone held upright writes it: the sensor's picture lying down, a rotation mark in the HEIF and again in the EXIF, and the place. */
    public function test_an_iphone_heic_comes_out_upright_and_without_its_place(): void
    {
        if (! extension_loaded('imagick')) $this->markTestSkipped('needs Imagick with HEIC, as in production');
        $heic = file_get_contents(base_path('tests/fixtures/box-photo-iphone.heic'));
        $p = OrderBoxPhoto::find($this->send($this->order($this->customer()), ['file' => UploadedFile::fake()->createWithContent('IMG_1.HEIC', $heic)])->assertStatus(201)->json('photo.id'));
        $this->assertSame([240, 320], [$p->width, $p->height]);
        $copy = Storage::disk('spaces')->get($p->display_path);
        $this->assertSame([240, 320], array_slice(getimagesizefromstring($copy), 0, 2));
        $this->assertStringNotContainsString('Exif', $copy);
        $im = new \Imagick();
        $im->readImageBlob($copy);
        $c = $im->getImagePixelColor(120, 20)->getColor(); // the light wall is at the top, not at a side
        $this->assertGreaterThan(170, min($c['r'], $c['g'], $c['b']));
    }

    public function test_heic_is_kept_as_it_is_with_a_jpeg_to_look_at(): void
    {
        $o = $this->order($this->customer());
        $heic = file_get_contents(base_path('tests/fixtures/box-photo.heic'));
        $r = $this->send($o, ['file' => UploadedFile::fake()->createWithContent('IMG_1.HEIC', $heic)])->assertStatus(201)->assertJsonPath('photo.mime', 'image/heic');
        $p = OrderBoxPhoto::find($r->json('photo.id'));
        $this->assertSame($heic, Storage::disk('spaces')->get($p->path));
        $customer = fn () => $this->actingAs($o->user)->getJson("/orders/{$o->id}/box-photos")->assertOk()->json('boxes.0.photos');
        if (! extension_loaded('imagick')) { // a server that cannot read it says so, and nothing that cannot be shown is offered
            $r->assertJsonPath('photo.preview_missing', true)->assertJsonPath('photo.url', null)->assertJsonPath('photo.thumb_url', null);
            $this->assertStringContainsString('el original está guardado', $r->json('message'));
            $this->assertNull($customer());
            $u = $this->updates();
            $this->assertSame([null, 'no_preview'], [$u[0]['main_photo'], $u[0]['message_blocked']]);
            // the phone's own copy
            $r = $this->send($o, ['file' => UploadedFile::fake()->createWithContent('IMG_2.HEIC', $heic), 'preview' => UploadedFile::fake()->createWithContent('p.jpg', base64_decode(self::JPEG))])->assertStatus(201)->assertJsonPath('photo.preview_missing', false);
            $this->assertStringContainsString('photo.jpg', $r->json('photo.url'));
            $this->assertCount(1, $customer());

            return;
        }
        $r->assertJsonPath('photo.preview_missing', false)->assertJsonPath('photo.width', 640)->assertJsonPath('photo.height', 480);
        $im = new \Imagick();
        $im->readImageBlob(Storage::disk('spaces')->get($p->display_path));
        $this->assertSame(['JPEG', 640, 480], [$im->getImageFormat(), $im->getImageWidth(), $im->getImageHeight()]);
        $this->assertGreaterThan(200, $im->getImagePixelColor(20, 20)->getColor()['r'], 'the red corner is where it was');
        $im->readImageBlob(Storage::disk('spaces')->get($p->thumb_path));
        $this->assertSame(480, $im->getImageWidth());
        $this->assertStringContainsString('photo.jpg', $customer()[0]['url']);
    }

    public function test_a_sideways_jpeg_is_shown_upright_small_enough_and_without_its_exif(): void
    {
        if (! extension_loaded('imagick')) $this->markTestSkipped('needs imagick (production has it)');
        $im = new \Imagick();
        $im->newPseudoImage(4000, 3000, 'plasma:');
        $im->setImageFormat('jpeg');
        $im->setImageCompressionQuality(99);
        // EXIF by hand: orientation 6, and a camera name to look for afterwards
        $tiff = "MM\0*\0\0\0\x08" . pack('n', 2) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('nnNN', 0x010F, 2, 12, 38) . pack('N', 0) . "WAREHOUSEGPS";
        $jpg = $im->getImageBlob();
        $app1 = "Exif\0\0" . $tiff;
        $jpg = substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
        $this->assertGreaterThan(5_000_000, strlen($jpg));
        $r = $this->send($this->order($this->customer()), ['file' => UploadedFile::fake()->createWithContent('a.jpg', $jpg)])->assertStatus(201)->assertJsonPath('photo.width', 3000)->assertJsonPath('photo.height', 4000);
        $p = OrderBoxPhoto::find($r->json('photo.id'));
        $this->assertSame($jpg, Storage::disk('spaces')->get($p->path));
        $shown = Storage::disk('spaces')->get($p->display_path);
        $this->assertStringNotContainsString('WAREHOUSEGPS', $shown);
        $this->assertLessThan(5_000_000, strlen($shown));
        [$w, $h] = getimagesizefromstring($shown);
        $this->assertSame([2250, 3000], [$w, $h]);
    }

    // ---- the order changes ------------------------------------------------------------------------

    public function test_photos_follow_their_boxes_through_a_new_bill(): void
    {
        $o = $this->order($this->customer(), ['Large@20', 'Small@6']);
        $large = $this->photo($o, 1);
        $small = $this->photo($o, 2);
        $deleted = $this->photo($o, 2);
        $deleted->delete();
        $rows = OrderBox::pluck('id')->all();
        $this->bill($o, ['Small@6', 'Large@20']);
        $this->assertSame([], array_intersect($rows, OrderBox::pluck('id')->all()), 'the rows really were recreated');
        $this->assertSame([2, 1, 1], [$large->fresh()->box_number, $small->fresh()->box_number, OrderBoxPhoto::withTrashed()->find($deleted->id)->box_number]);
        $this->assertSame('rebilled', $large->fresh()->history[0]['what']);

        // the small one became a medium: its photo is not of that box
        $this->later(5);
        $this->bill($o, ['Medium@12', 'Large@21']);
        $this->assertSame(2, $large->fresh()->box_number, 'a kilo more is the same box');
        $s = $small->fresh();
        $this->assertSame([null, true], [$s->box_number, $s->needs_check]);
        $d = $this->detail($o);
        $this->assertSame('estaba en Caja 1, Small', $d['unassigned'][0]['was_box']);
        $this->assertSame([[], 1], [$d['boxes'][0]['photos'], count($d['boxes'][1]['photos'])]);
        $this->assertSame('2026-12-30T01:05:00+00:00', $d['order']['last_photo_at'], 'the customer\'s message waits again');

        // a person says where it goes
        $this->actingAs($this->admin)->patchJson("/admin/box-photos/{$small->id}", ['box_number' => 1])->assertOk()->assertJsonPath('photo.needs_check', false)->assertJsonPath('photo.was_box', null)->assertJsonPath('photo.box_label', 'Medium 50x40x30');
    }

    public function test_one_box_before_and_after_keeps_its_photos_whatever_its_size(): void
    {
        $o = $this->order($this->customer(), ['Large@20']);
        $p = $this->photo($o);
        $this->bill($o, ['Small@6']);
        $this->assertSame([1, 'Small 42x27x32', false], [$p->fresh()->box_number, $p->fresh()->box_label, $p->fresh()->needs_check]);
    }

    public function test_photos_taken_before_the_bill_go_to_the_only_box_or_wait(): void
    {
        $one = $this->order($this->customer(), [], ['status' => 'packages_complete']);
        $p = $this->photo($one);
        $this->assertSame([null, false], [$p->box_number, $p->needs_check]);
        $this->assertStringContainsString('todavía no tiene cajas', $this->send($one, ['box_number' => 1])->assertStatus(422)->json('message'));
        $this->bill($one, ['Large']);
        $this->assertSame(1, $p->fresh()->box_number);

        $two = $this->order($this->customer(), [], ['status' => 'packages_complete']);
        $q = $this->photo($two);
        $this->bill($two, ['Large', 'Small']);
        $this->assertNull($q->fresh()->box_number);
        $this->assertFalse($q->fresh()->needs_check);
        // put "without a box" on purpose: a later bill with one box does not decide for the person
        $this->bill($two, ['Large']);
        $this->assertNull($q->fresh()->box_number);
    }

    public function test_a_cancelled_bill_and_a_new_one_put_every_photo_back(): void
    {
        $o = $this->order($this->customer(), ['Large@20', 'Small@6']);
        DB::table('order_items')->insert(['order_id' => $o->id, 'product_name' => 'jeans']);
        $large = $this->photo($o, 1);
        $small = $this->photo($o, 2);
        $this->told($o, 2, $small)->assertStatus(201);
        $this->actingAs($this->admin)->postJson("/admin/orders/{$o->id}/cancel-consolidation")->assertOk();
        $d = $this->detail($o);
        $this->assertSame([[], 2, 'estaba en Caja 1, Large'], [$d['boxes'], count($d['unassigned']), $d['unassigned'][0]['was_box']]);
        $this->assertNull($this->actingAs($o->user)->getJson("/orders/{$o->id}/box-photos")->json('boxes.0'));
        $this->bill($o, ['Small@6', 'Large@20', 'Medium']);
        $this->assertSame([2, 1], [$large->fresh()->box_number, $small->fresh()->box_number]);
        $this->assertFalse($small->fresh()->needs_check);
        $this->assertSame(1, OrderBoxPhotoUpdate::first()->box_number, 'what the customer was told goes with the box');
    }

    public function test_editing_the_order(): void
    {
        $o = $this->order($this->customer(), ['Large@20', 'Large@20', 'Small@6']);
        [$a, $b, $c] = [$this->photo($o, 1), $this->photo($o, 2), $this->photo($o, 3)];
        $rows = OrderBox::orderBy('id')->get();
        $keep = fn ($r, $over = []) => $over + ['id' => $r->id, 'stripe_price_id' => $r->stripe_price_id, 'quantity' => $r->quantity];
        // the first Large removed, the Small measured again
        $this->actingAs($this->admin)->putJson("/admin/management/orders/{$o->id}", ['boxes' => [$keep($rows[1]), $keep($rows[2], ['weight' => 9, 'length' => 50])]])->assertOk();
        $this->assertSame([null, 1, 2], [$a->fresh()->box_number, $b->fresh()->box_number, $c->fresh()->box_number]);
        $this->assertTrue($a->fresh()->needs_check);
        $this->assertSame('Small 50x27x32', $c->fresh()->box_label);
        // the box screen's measurements
        $this->actingAs($this->admin)->putJson("/admin/boxes/{$rows[2]->id}", ['length' => 42])->assertOk();
        $this->assertSame([2, 'Small 42x27x32'], [$c->fresh()->box_number, $c->fresh()->box_label]);
        // all boxes cleared
        $this->actingAs($this->admin)->putJson("/admin/management/orders/{$o->id}", ['boxes' => ''])->assertOk();
        $this->assertSame(0, OrderBox::count());
        $this->assertSame(3, OrderBoxPhoto::whereNull('box_number')->count());
        $this->bill($o, ['Small@9', 'Large@20']);
        $this->assertSame([null, 2, 1], [$a->fresh()->box_number, $b->fresh()->box_number, $c->fresh()->box_number]);
    }

    public function test_a_failed_bill_changes_nothing(): void
    {
        $o = $this->order($this->customer(), ['Large@20', 'Small@6']);
        $p = $this->photo($o, 2);
        // Stripe payment: the fake has no invoice create, so it fails after the boxes were rewritten
        $this->actingAs($this->admin)->postJson("/admin/orders/{$o->id}/consolidate", ['planned_ship_date' => '2026-12-29', 'boxes' => [['stripe_price_id' => 'price_medium']]]);
        $this->assertSame([2, false], [$p->fresh()->box_number, $p->fresh()->needs_check]);
        $this->assertSame(['Large Box', 'Small Box'], OrderBox::orderBy('id')->pluck('box_name')->all());
    }

    public function test_a_merge_takes_the_photos_along_and_a_photo_still_on_the_phone_finds_the_order(): void
    {
        $ana = $this->customer();
        $target = $this->order($ana, ['Large@20'], ['status' => 'paid']);
        $source = $this->order($ana, ['Large@20']);
        $mine = $this->photo($target);
        $came = $this->photo($source);
        $hidden = $this->photo($source);
        $hidden->delete();
        $this->told($source, 1, $came);
        $this->actingAs($this->admin)->postJson('/admin/orders/merge', ['order_ids' => [$source->id, $target->id]])->assertOk();
        $this->assertNull(Order::find($source->id));
        $this->assertSame([$target->id, 1, false], [$mine->fresh()->order_id, $mine->fresh()->box_number, $mine->fresh()->needs_check]);
        $c = $came->fresh();
        $this->assertSame([$target->id, null, true, $target->order_number], [$c->order_id, $c->box_number, $c->needs_check, $c->order_number]);
        $this->assertSame($target->id, OrderBoxPhoto::withTrashed()->find($hidden->id)->order_id);
        $this->assertSame("estaba en Caja 1, Large, de la orden {$source->order_number}", $this->detail($target)['unassigned'][0]['was_box'], 'never on the other order\'s Large');
        $this->assertNull(OrderBoxPhotoUpdate::first()->box_number, 'the target\'s own box was not told');

        $this->send($source->id, ['client_id' => 'late'])->assertStatus(201)->assertJsonPath('photo.order_id', $target->id);
        $this->assertSame($target->id, $this->detail($source->id)['order']['order_id']);
        $this->actingAs($this->admin)->getJson("/admin/box-photos/orders?search={$source->order_number}")->assertJsonPath('orders.0.order_id', $target->id);
        // merged again: still found
        $last = $this->order($ana, ['Small'], ['status' => 'shipped']);
        $this->actingAs($this->admin)->postJson('/admin/orders/merge', ['order_ids' => [$target->id, $last->id]])->assertOk();
        $this->assertSame($last->id, $this->detail($source->id)['order']['order_id']);
        $this->assertSame(4, OrderBoxPhoto::withTrashed()->where('order_id', $last->id)->count());
    }

    public function test_box_prep_merges_and_bills_in_one_go_and_the_photos_find_their_boxes(): void
    {
        $polet = $this->customer('Polet Mata');
        $a = $this->order($polet, [], ['status' => 'packages_complete', 'created_at' => now()->subDay()]);
        $b = $this->order($polet, ['Small@6', 'Medium@12'], ['status' => 'packages_complete']);
        $loose = $this->photo($a);
        $small = $this->photo($b, 1);
        $medium = $this->photo($b, 2);
        $this->actingAs($this->admin)->postJson('/admin/box-prep/bill', ['customer_id' => $polet->id, 'expect' => ['name' => 'Polet Mata'], 'ship_date' => '2026-12-30', 'idempotency_key' => 'k1', 'payment_method' => 'manual_transfer', 'boxes' => [
            ['stripe_price_id' => 'price_large', 'length' => 66, 'width' => 40, 'height' => 38], ['stripe_price_id' => 'price_small', 'length' => 42, 'width' => 27, 'height' => 32, 'weight' => 6]]])->assertOk()->assertJsonPath('order', 'merge');
        $this->assertNull(Order::find($b->id));
        $this->assertSame([$a->id, 2, false], [$small->fresh()->order_id, $small->fresh()->box_number, $small->fresh()->needs_check]);
        $this->assertSame([$a->id, null, true], [$medium->fresh()->order_id, $medium->fresh()->box_number, $medium->fresh()->needs_check]);
        $this->assertSame([null, false], [$loose->fresh()->box_number, $loose->fresh()->needs_check]);
    }

    public function test_a_split_leaves_the_boxes_and_their_photos_where_they_are(): void
    {
        $o = $this->order($this->customer(), ['Large', 'Small']);
        $items = array_map(fn ($n) => DB::table('order_items')->insertGetId(['order_id' => $o->id, 'product_name' => $n]), ['a', 'b']);
        $p = $this->photo($o, 2);
        $r = $this->actingAs($this->admin)->postJson("/admin/orders/{$o->id}/split", ['item_ids' => [$items[1]]])->assertOk();
        $this->assertSame([$o->id, 2], [$p->fresh()->order_id, $p->fresh()->box_number]);
        $this->assertSame([], $this->detail($r->json('data.new_order.id'))['boxes']);
    }

    public function test_every_way_of_deleting_an_order_keeps_its_photos_findable(): void
    {
        $ana = $this->customer('Zoila Pérez');
        $delete = [
            fn ($o) => $this->actingAs($this->admin)->deleteJson("/admin/orders/{$o->id}"),
            fn ($o) => $this->actingAs($this->admin)->deleteJson("/admin/management/orders/{$o->id}"),
            fn ($o) => $this->actingAs($this->admin)->deleteJson('/admin/orders/bulk', ['order_ids' => [$o->id]]),
            fn ($o) => $this->actingAs($this->admin)->postJson("/admin/orders/{$o->id}/cancel-consolidation", ['delete' => true]),
            fn ($o) => $this->actingAs($ana)->deleteJson("/orders/{$o->id}"),
        ];
        $orders = [];
        foreach ($delete as $i => $do) {
            $orders[] = $o = $this->order($ana, ['Large'], $i === 4 ? ['status' => 'collecting'] : []);
            $this->photo($o);
            $do($o)->assertOk();
            $this->assertNull(Order::find($o->id));
        }
        $this->assertSame(5, OrderBoxPhoto::count());
        $found = $this->actingAs($this->admin)->getJson('/admin/box-photos/orders?search=zoila')->assertOk()->json('orders');
        $this->assertCount(5, $found);
        $this->assertSame([true, 'Zoila Pérez', 1], [$found[0]['order_deleted'], $found[0]['customer'], $found[0]['boxes'][0]['photos']]);
        // and with the customer's account gone too
        User::whereKey($ana->id)->delete();
        $this->assertCount(5, $this->getJson('/admin/box-photos/orders?search=zoila')->json('orders'));
        $d = $this->detail($orders[0]->id);
        $this->assertSame([true, $orders[0]->order_number, 'Large 66x40x38', 1], [$d['order']['order_deleted'], $d['order']['order_number'], $d['boxes'][0]['label'], count($d['boxes'][0]['photos'])]);
        // a photo of it that was still on a phone is not lost in silence
        $this->assertStringContainsString('ya no existe', $this->send($orders[0]->id)->assertStatus(404)->json('message'));
    }

    public function test_a_photo_that_was_on_the_phone_while_the_order_was_billed_again_goes_to_the_box_it_was_taken_for(): void
    {
        $o = $this->order($this->customer(), ['Large@20', 'Small@6']);
        $this->bill($o, ['Small@6', 'Large@20']);
        $this->send($o, ['box_number' => 1, 'box_label' => 'Large 66x40x38'])->assertStatus(201)->assertJsonPath('photo.box_number', 2);
        $this->send($o, ['box_number' => 1, 'box_label' => 'Small 42x27x32'])->assertJsonPath('photo.box_number', 1);
        $r = $this->send($o, ['box_number' => 3, 'box_label' => 'Medium 50x40x30'])->assertStatus(201)->assertJsonPath('photo.box_number', null)->assertJsonPath('photo.needs_check', true)->assertJsonPath('photo.was_box', 'estaba en Caja 3, Medium');
        $this->assertStringContainsString('La caja cambió', $r->json('message'));
    }

    public function test_billing_works_before_the_migration_has_run(): void
    {
        $o = $this->order($this->customer(), ['Large']);
        foreach (['order_merges', 'order_box_holds', 'order_box_photo_updates', 'order_box_photo_settings', 'order_box_photos'] as $t) Schema::drop($t);
        $this->bill($o, ['Small']);
        $this->actingAs($this->admin)->deleteJson("/admin/orders/{$o->id}")->assertOk();
    }

    // ---- moving, deleting -------------------------------------------------------------------------

    public function test_moving_keeps_who_and_when(): void
    {
        $o = $this->order($this->customer(), ['Large', 'Small']);
        $beto = $this->order($this->customer('Beto'));
        $p = $this->photo($o, 1);
        $url = "/admin/box-photos/{$p->id}";
        $this->actingAs($this->admin)->patchJson($url, ['box_number' => 2, 'by_name' => 'Pal de Erick'])->assertOk()->assertJsonPath('photo.box_label', 'Small 42x27x32');
        $this->patchJson($url, ['box_number' => 7])->assertStatus(422)->assertJsonPath('boxes_total', 2);
        $this->patchJson($url, ['box_number' => null])->assertOk()->assertJsonPath('photo.box_number', null)->assertJsonPath('photo.needs_check', false);
        $this->later(3);
        $this->patchJson($url, ['order_id' => $beto->id, 'note' => 'era de Beto'])->assertOk()->assertJsonPath('photo.box_number', 1)->assertJsonPath('photo.note', 'era de Beto');
        $h = $p->fresh()->history;
        $this->assertSame([$this->admin->id, 'moved', 'Pal de Erick', 1, 2], [$h[0]['by'], $h[0]['what'], $h[0]['by_name'], $h[0]['from']['box'], $h[0]['to']['box']]);
        $this->assertSame([$o->id, $beto->id, '2026-12-30T01:03:00+00:00'], [$h[2]['from']['order_id'], $h[2]['to']['order_id'], $h[2]['at']]);
        $this->assertSame('Beto', $p->fresh()->customer_name);
        foreach ([$o, $beto] as $x) $this->assertSame('2026-12-30T01:03:00+00:00', $this->detail($x)['order']['last_photo_at'], 'both messages wait again');
        $this->patchJson($url, ['order_id' => 9999])->assertStatus(404);
    }

    public function test_deleting_only_hides_and_restore_brings_it_back(): void
    {
        $o = $this->order($this->customer());
        $p = $this->photo($o);
        $this->actingAs($this->admin)->deleteJson("/admin/box-photos/{$p->id}")->assertOk()->assertJsonPath('photo.deleted', true);
        $this->assertSame($this->admin->id, OrderBoxPhoto::withTrashed()->find($p->id)->deleted_by);
        Storage::disk('spaces')->assertExists($p->path);
        $d = $this->detail($o);
        $this->assertSame([1, []], [$d['deleted'], $d['boxes'][0]['photos']]);
        $this->assertSame($p->id, $this->detail($o, '?with_deleted=1')['deleted_photos'][0]['id']);
        $this->patchJson("/admin/box-photos/{$p->id}", ['box_number' => 1])->assertStatus(409);
        $this->postJson("/admin/box-photos/{$p->id}/restore")->assertOk()->assertJsonPath('photo.deleted', false);
        $this->assertSame(['deleted', 'restored'], array_column($p->fresh()->history, 'what'));
        $this->deleteJson('/admin/box-photos/999')->assertStatus(404);
    }

    // ---- lists ------------------------------------------------------------------------------------

    public function test_the_day_is_tijuanas_and_pending_starts_when_the_feature_does(): void
    {
        $ana = $this->customer();
        $today = $this->order($ana, ['Large', 'Small']);
        $this->order($ana, ['Large'], ['planned_ship_date' => '2026-12-30']);
        $this->order($ana, ['Large'], ['status' => 'cancelled']);
        $before = $this->order($this->customer('Beto'), ['Large', 'Small'], ['planned_ship_date' => '2026-12-28']);
        $old = $this->order($ana, ['Large'], ['planned_ship_date' => '2026-12-26']);
        $this->assertSame([], $this->actingAs($this->admin)->getJson('/admin/box-photos/day')->assertOk()->json('pending'), 'no photo yet: the feature has not started');
        $this->photo($before, 2);
        $this->photo($today, 1);
        config(['box_photos.start_date' => '2026-12-27']);
        $r = $this->getJson('/admin/box-photos/day')->assertJsonPath('date', '2026-12-29')->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.order_id', $today->id)->assertJsonPath('orders.0.customer', 'Ana López')->assertJsonPath('orders.0.boxes.0.photos', 1)->assertJsonPath('orders.0.boxes.1.photos', 0)
            ->assertJsonPath('orders.0.boxes.1.label', 'Small 42x27x32');
        $this->assertNotNull($r->json('orders.0.boxes.0.thumb'));
        $this->assertSame([[$before->id, 1, '2026-12-28']], array_map(fn ($p) => [$p['order_id'], $p['number'], $p['ship_date']], $r->json('pending')));
        config(['box_photos.start_date' => null]); // from the day of the first photo: the 29th
        $this->getJson('/admin/box-photos/day')->assertJsonPath('pending', []);
        $this->getJson('/admin/box-photos/day?date=29/12/2026')->assertStatus(422);
        // after midnight UTC and before midnight in Tijuana it is still the 29th; at 8 a.m. UTC it is the 30th
        $this->later(7 * 60);
        $this->assertSame([[$today->id, 2, 2]], array_map(fn ($p) => [$p['order_id'], $p['number'], $p['boxes_total']], $this->getJson('/admin/box-photos/day')->assertJsonPath('date', '2026-12-30')->json('pending')));
    }

    public function test_search_by_name_phone_email_or_number(): void
    {
        $ana = $this->customer('Ana María López', ['phone' => '+526649998877', 'email' => 'ana.ml@example.com']);
        $o = $this->order($ana, ['Large']);
        $new = $this->order($ana, ['Small'], ['created_at' => now()->addMinute()]);
        $this->order($this->customer('Beto'));
        foreach (['lópez ana', '664 999 8877', '+52 1 664 999 8877', 'ana.ml@', 'maría'] as $q) {
            $this->assertSame([$new->id, $o->id], array_column($this->actingAs($this->admin)->getJson('/admin/box-photos/orders?' . http_build_query(['search' => $q]))->assertOk()->json('orders'), 'order_id'), $q);
        }
        $this->getJson("/admin/box-photos/orders?search={$o->order_number}")->assertJsonCount(1, 'orders');
        $this->getJson('/admin/box-photos/orders?search=%25%25')->assertStatus(422);
        $this->getJson('/admin/box-photos/orders?search=nadie')->assertJsonPath('orders', []);
        for ($i = 0; $i < 12; $i++) $this->order($ana);
        $this->getJson('/admin/box-photos/orders?search=lópez')->assertJsonCount(10, 'orders');
    }

    // ---- who --------------------------------------------------------------------------------------

    public function test_who_can_do_what(): void
    {
        $o = $this->order($me = $this->customer());
        $p = $this->photo($o);
        $mau = $this->staff('warehouse');
        $this->send($o, [], $mau, 'employee')->assertStatus(201)->assertJsonPath('photo.by', 'Mau');
        $this->actingAs($mau)->getJson('/employee/box-photos/day')->assertOk();
        $this->actingAs($mau)->getJson("/employee/orders/{$o->id}/box-photos")->assertOk();
        $this->actingAs($mau)->patchJson("/employee/box-photos/{$p->id}", ['note' => 'x'])->assertOk();
        $this->actingAs($mau)->getJson('/admin/box-photos/day')->assertStatus(403);
        foreach ([$this->staff('shopping'), $me] as $u) {
            foreach (['admin', 'employee'] as $ns) {
                $this->actingAs($u)->getJson("/{$ns}/box-photos/day")->assertStatus(403);
                $this->actingAs($u)->getJson("/{$ns}/box-photos/orders?search=ana")->assertStatus(403);
                $this->actingAs($u)->getJson("/{$ns}/orders/{$o->id}/box-photos")->assertStatus(403);
                $this->send($o, [], $u, $ns)->assertStatus(403);
                $this->actingAs($u)->patchJson("/{$ns}/box-photos/{$p->id}", ['hidden' => true])->assertStatus(403);
                $this->actingAs($u)->deleteJson("/{$ns}/box-photos/{$p->id}")->assertStatus(403);
                $this->actingAs($u)->postJson("/{$ns}/box-photos/{$p->id}/restore")->assertStatus(403);
                $this->actingAs($u)->patchJson("/{$ns}/orders/{$o->id}/box-photos/settings", ['message_blocked' => true])->assertStatus(403);
                $this->actingAs($u)->postJson("/{$ns}/orders/{$o->id}/box-photos/holds", ['reason' => 'otro', 'photo_ids' => [$p->id]])->assertStatus(403);
            }
            $this->actingAs($u)->getJson('/box-photos/updates?since=2026-12-01')->assertStatus(403);
            $this->actingAs($u)->postJson('/box-photos/updates/told', [])->assertStatus(403);
        }
        $this->app['auth']->forgetGuards();
        $this->getJson("/orders/{$o->id}/box-photos")->assertStatus(401);
        $this->getJson('/box-photos/updates?since=2026-12-01')->assertStatus(401);
    }

    public function test_the_customer_sees_only_what_they_may_of_their_own_order(): void
    {
        $me = $this->customer();
        $o = $this->order($me, ['Large', 'Small', 'Medium']);
        $shown = $this->photo($o, 1, ['note' => 'interno', 'uploaded_by_name' => 'Erick']);
        $hidden = $this->photo($o, 1);
        $this->patchJson("/admin/box-photos/{$hidden->id}", ['hidden' => true])->assertOk()->assertJsonPath('photo.visible', false);
        $this->photo($o, 1)->delete();
        $this->photo($o); // without a box
        $held = $this->photo($o, 2);
        $this->postJson("/admin/orders/{$o->id}/box-photos/holds", ['reason' => 'baterias', 'photo_ids' => [$held->id]])->assertStatus(201);
        $r = $this->actingAs($me)->getJson("/orders/{$o->id}/box-photos")->assertOk()->assertJsonPath('visible', true)->assertJsonPath('boxes_total', 3)->assertJsonCount(1, 'boxes')->assertJsonCount(1, 'boxes.0.photos')->assertJsonPath('boxes.0.photos.0.id', $shown->id);
        foreach (['interno', 'Erick', 'hold', 'original_url', 'hidden', 'history'] as $secret) $this->assertStringNotContainsString($secret, str_replace('original.jpg', '', $r->getContent()));
        $this->assertStringContainsString('expiration=', $r->json('boxes.0.photos.0.url'));
        $this->actingAs($this->customer('Otra'))->getJson("/orders/{$o->id}/box-photos")->assertStatus(403);
        $this->actingAs($me)->getJson('/orders/9999/box-photos')->assertStatus(404);
        $this->assertStringNotContainsString('box-photos/', $this->actingAs($me)->getJson("/orders/{$o->id}")->getContent());

        config(['box_photos.customer_visible' => false]);
        $this->actingAs($me)->getJson("/orders/{$o->id}/box-photos")->assertOk()->assertJsonPath('visible', false)->assertJsonPath('boxes', []);
        $this->assertSame('off', $this->updates()[0]['message_blocked']);
        $this->assertTrue((require base_path('config/box_photos.php'))['customer_visible'], 'on unless it is switched off');
    }

    // ---- the customer's message -------------------------------------------------------------------

    public function test_updates_give_one_entry_per_box_and_told_is_once(): void
    {
        $me = $this->customer();
        $o = $this->order($me, ['Large', 'Small']);
        $a = $this->photo($o, 1);
        $u = $this->updates();
        $this->assertCount(1, $u);
        $this->assertSame([$me->id, $o->id, "https://boxly.test/app/orders/{$o->id}", 1, 2, 'Large 66x40x38', $a->id, 1, '2026-12-30T01:00:00+00:00', false, null, null], [$u[0]['customer']['id'], $u[0]['order_id'], $u[0]['order_url'], $u[0]['box_number'],
            $u[0]['boxes_total'], $u[0]['box_label'], $u[0]['main_photo']['id'], $u[0]['photo_count'], $u[0]['last_photo_at'], $u[0]['order_complete'], $u[0]['told_at'], $u[0]['message_blocked']]);
        $this->assertStringContainsString('expiration=' . now()->addHours(48)->getTimestamp(), $u[0]['main_photo']['jpeg_url']);
        $this->later(10);
        $b = $this->photo($o, 2);
        $second = $this->photo($o, 1);
        $u = $this->updates();
        $this->assertSame([true, '2026-12-30T01:10:00+00:00'], [$u[0]['order_complete'], $u[0]['last_photo_at']]);
        $this->assertSame([], $this->updates(until: '2026-12-30T01:05:00Z'), 'its last photo is newer');
        $this->assertSame([], $this->updates(since: '2026-12-30T01:10:00Z'));
        $this->assertSame('2026-12-30T01:40:00+00:00', $this->detail($o)['order']['notify_at']);

        // the photo the staff chose
        $this->patchJson("/admin/box-photos/{$second->id}", ['main' => true])->assertOk();
        $this->assertSame($second->id, $this->updates()[0]['main_photo']['id']);
        $this->patchJson("/admin/box-photos/{$a->id}", ['main' => true])->assertOk();
        $this->assertFalse($second->fresh()->is_main);
        $this->patchJson("/admin/box-photos/{$a->id}", ['hidden' => true])->assertOk();
        $this->assertSame($second->id, $this->updates()[0]['main_photo']['id'], 'a hidden one is not sent');
        $this->patchJson("/admin/box-photos/{$a->id}", ['main' => true])->assertStatus(422);

        $this->told($o, 1, $second)->assertStatus(201)->assertJsonPath('data.told_at', '2026-12-30T01:32:00+00:00');
        $this->told($o, 1, $second)->assertStatus(200)->assertJsonPath('already', true);
        $this->told($o, 1, $a, ['message_id' => 'another'])->assertStatus(200)->assertJsonPath('data.photo_id', $second->id);
        $this->assertSame(1, OrderBoxPhotoUpdate::count());
        $this->assertSame(['2026-12-30T01:32:00+00:00', null], array_column($this->updates(), 'told_at'));
        $this->assertNull($this->detail($o)['order']['told_at']);
        $this->told($o, 2, $b)->assertStatus(201);
        $this->assertSame(['2026-12-30T01:32:00+00:00', null], [$this->detail($o)['order']['told_at'], $this->detail($o)['order']['notify_at']]);
        $this->actingAs($this->admin)->postJson('/box-photos/updates/told', ['order_id' => $o->id, 'box_number' => 9])->assertStatus(422);
    }

    public function test_the_told_mark_follows_the_box_and_never_another_customer(): void
    {
        $o = $this->order($this->customer(), ['Large@20', 'Small@6']);
        $p = $this->photo($o, 1);
        $s = $this->photo($o, 2);
        $this->told($o, 1, $p)->assertStatus(201);
        $this->bill($o, ['Small@6', 'Large@20']);
        $this->assertSame([1 => null, 2 => '2026-12-30T01:32:00+00:00'], array_column($this->updates(), 'told_at', 'box_number'));
        // read as box 2, sent, and only then told: the box is number 1 by now
        $this->told($o, 2, $s)->assertJsonPath('data.box_number', 1);
        // its box is gone; the person puts the photo in the new one: the customer is not told about it again
        $this->bill($o, ['Small@6', 'Medium@20']);
        $this->assertNull(OrderBoxPhotoUpdate::where('photo_id', $p->id)->first()->box_number);
        $this->patchJson("/admin/box-photos/{$p->id}", ['box_number' => 2])->assertOk();
        $this->assertSame(2, OrderBoxPhotoUpdate::where('photo_id', $p->id)->first()->box_number);
        // moved to somebody else's order: they were not told
        $beto = $this->order($this->customer('Beto'));
        $this->patchJson("/admin/box-photos/{$p->id}", ['order_id' => $beto->id])->assertOk();
        $this->assertSame([null], array_column(array_filter($this->updates(), fn ($u) => $u['order_id'] === $beto->id), 'told_at'));
        // the whole order given to another customer
        $carla = $this->customer('Carla');
        $o->forceFill(['user_id' => $carla->id])->saveQuietly();
        $this->assertSame([null], array_values(array_unique(array_column(array_filter($this->updates(), fn ($u) => $u['order_id'] === $o->id), 'told_at'))));
        $this->bill($o->fresh(), ['Small@6', 'Medium@20']);
        $this->assertNotSame($carla->id, OrderBoxPhotoUpdate::first()->customer_id);
    }

    public function test_no_avisar_and_a_cancelled_order(): void
    {
        $o = $this->order($this->customer());
        $this->photo($o);
        $url = "/admin/orders/{$o->id}/box-photos/settings";
        $this->patchJson($url, ['message_blocked' => true])->assertOk()->assertJsonPath('order.message_blocked', true)->assertJsonPath('order.message_blocked_by', 'Erick')->assertJsonPath('order.notify_at', null);
        $this->assertSame('staff', $this->updates()[0]['message_blocked']);
        $this->later(120);
        $this->patchJson($url, ['message_blocked' => false])->assertOk()->assertJsonPath('order.last_photo_at', '2026-12-30T03:00:00+00:00');
        $this->assertNull($this->updates()[0]['message_blocked']);
        $this->patchJson($url, [])->assertStatus(422);
        $o->forceFill(['status' => 'cancelled'])->saveQuietly();
        $this->assertSame('cancelled', $this->updates()[0]['message_blocked']);
    }

    public function test_suites_limited_token_reaches_the_updates_and_nothing_else(): void
    {
        $o = $this->order($this->customer());
        $p = $this->photo($o);
        $this->app['auth']->forgetGuards();
        $as = fn (array $abilities) => ['Authorization' => 'Bearer ' . $this->admin->createToken('suite', $abilities)->plainTextToken, 'Accept' => 'application/json'];
        $suite = $as(['box-photos:updates']);
        $this->getJson('/box-photos/updates?since=2026-12-01', $suite)->assertOk()->assertJsonCount(1, 'data.updates');
        $this->postJson('/box-photos/updates/told', ['order_id' => $o->id, 'box_number' => 1, 'photo_id' => $p->id], $suite)->assertStatus(201);
        $this->getJson('/admin/box-photos/day', $suite)->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->getJson('/box-photos/updates?since=2026-12-01', $as(['label-scans:arrivals']))->assertStatus(403);
        // the Pal's full key: it opens a hold and never decides one
        $this->app['auth']->forgetGuards();
        $pal = $as(['*']);
        $id = $this->postJson("/admin/orders/{$o->id}/box-photos/holds", ['reason' => 'armas', 'photo_ids' => [$p->id], 'by_name' => 'Erick por Suite'], $pal)->assertStatus(201)->assertJsonPath('hold.by', 'Erick por Suite')->json('hold.id');
        $this->assertStringContainsString('una persona', $this->patchJson("/admin/box-photos/holds/{$id}", ['resolution' => 'enviar'], $pal)->assertStatus(403)->json('message'));
        $this->assertNull(OrderBoxHold::find($id)->resolved_at);
    }

    // ---- "no se puede enviar" -----------------------------------------------------------------------

    public function test_a_hold_keeps_its_photos_and_the_message_from_the_customer_until_a_person_decides(): void
    {
        $me = $this->customer();
        $o = $this->order($me, ['Large', 'Small'], ['status' => 'paid']);
        $ok = $this->photo($o, 1);
        $bad = $this->photo($o, 2, ['for_hold' => 1]);
        $this->photo($o, 2);
        $sees = fn () => collect($this->actingAs($me)->getJson("/orders/{$o->id}/box-photos")->json('boxes'))->flatMap(fn ($b) => array_column($b['photos'], 'id'))->all();
        $this->assertNotContains($bad->id, $sees(), 'not even before its hold arrives');
        $url = "/admin/orders/{$o->id}/box-photos/holds";
        $this->actingAs($this->admin);
        $this->assertStringContainsString('Líquidos o aerosoles', $this->postJson($url, ['reason' => 'raro', 'photo_ids' => [$bad->id]])->assertStatus(422)->json('message'));
        $this->postJson($url, ['reason' => 'liquidos'])->assertStatus(422);
        $this->postJson($url, ['reason' => 'liquidos', 'photo_ids' => []])->assertStatus(422);
        $this->postJson($url, ['reason' => 'liquidos', 'photo_ids' => [$bad->id, 9999]])->assertStatus(422)->assertJsonPath('code', 'photo_not_found');
        $body = ['reason' => 'liquidos', 'note' => 'perfume de 1 L', 'client_ids' => [$bad->client_id], 'client_id' => 'h1'];
        $r = $this->postJson($url, $body)->assertStatus(201)->assertJsonPath('hold.box_number', 2)->assertJsonPath('hold.title', 'Revisar: puede que no se pueda enviar')->assertJsonPath('hold.reason_text', 'Líquidos o aerosoles')->assertJsonPath('hold.by', 'Erick');
        $id = $r->json('hold.id');
        $this->postJson($url, $body)->assertStatus(200)->assertJsonPath('hold.id', $id)->assertJsonPath('already', true);
        $this->assertSame(['hold'], array_values(array_unique(array_column($this->updates(), 'message_blocked'))));
        $this->assertNotContains($bad->id, $sees());
        $this->assertContains($ok->id, $sees());
        $d = $this->detail($o);
        $this->assertSame([$id, $id, true], [$d['boxes'][1]['hold']['id'], $d['holds'][0]['id'], $d['boxes'][1]['photos'][0]['on_hold']]);
        $this->getJson('/admin/box-photos/day')->assertJsonPath('orders.0.boxes.1.hold.id', $id)->assertJsonPath('orders.0.holds.0.id', $id);

        // decided: it ships
        $this->later(60);
        $this->patchJson("/admin/box-photos/holds/{$id}", ['resolution' => 'tal vez'])->assertStatus(422);
        $this->patchJson("/admin/box-photos/holds/{$id}", ['resolution' => 'enviar', 'resolution_note' => 'es agua'])->assertOk()->assertJsonPath('hold.resolved_by', 'Erick')->assertJsonPath('hold.resolution_text', 'Sí se envía');
        $this->assertContains($bad->id, $sees());
        $u = $this->updates();
        $this->assertSame([null, '2026-12-30T02:00:00+00:00'], [$u[0]['message_blocked'], $u[0]['last_photo_at']], 'the 30 minutes start over');
        $this->actingAs($this->admin)->patchJson("/admin/box-photos/holds/{$id}", ['resolution' => 'enviar'])->assertOk();
        $this->patchJson("/admin/box-photos/holds/{$id}", ['resolution' => 'devolver'])->assertStatus(409);
        $this->patchJson('/admin/box-photos/holds/99', ['resolution' => 'enviar'])->assertStatus(404);
        $this->actingAs($this->staff('warehouse'))->patchJson("/employee/box-photos/holds/{$id}", ['resolution' => 'enviar'])->assertStatus(405); // the warehouse has no such route
    }

    public function test_taken_out_stays_hidden_and_a_photo_in_two_holds_waits_for_both(): void
    {
        $me = $this->customer();
        $o = $this->order($me);
        $p = $this->photo($o);
        $hold = fn () => $this->actingAs($this->admin)->postJson("/admin/orders/{$o->id}/box-photos/holds", ['reason' => 'otro', 'photo_ids' => [$p->id]])->assertStatus(201)->json('hold.id');
        [$a, $b] = [$hold(), $hold()];
        $this->patchJson("/admin/box-photos/holds/{$b}", ['resolution' => 'enviar'])->assertOk();
        $this->assertSame($a, $p->fresh()->hold_id);
        $this->patchJson("/admin/box-photos/holds/{$a}", ['resolution' => 'retirado'])->assertOk();
        $p = $p->fresh();
        $this->assertSame([null, 'retirado'], [$p->hold_id, $p->hidden_why]);
        $this->assertSame([], $this->actingAs($me)->getJson("/orders/{$o->id}/box-photos")->json('boxes'));
        $this->assertSame(2, OrderBoxHold::count());
    }

    public function test_a_hold_goes_with_its_box_and_with_a_merge(): void
    {
        $ana = $this->customer();
        $o = $this->order($ana, ['Large@20', 'Small@6']);
        $p = $this->photo($o, 2);
        $id = $this->postJson("/admin/orders/{$o->id}/box-photos/holds", ['reason' => 'otro', 'photo_ids' => [$p->id]])->json('hold.id');
        $this->bill($o, ['Small@6', 'Large@20']);
        $this->assertSame(1, OrderBoxHold::find($id)->box_number);
        $into = $this->order($ana, ['Medium'], ['status' => 'paid']);
        $this->photo($into);
        $this->postJson('/admin/orders/merge', ['order_ids' => [$o->id, $into->id]])->assertOk();
        $h = OrderBoxHold::find($id);
        $this->assertSame([$into->id, null, 'Caja 1, Small, de la orden ' . $o->order_number], [$h->order_id, $h->box_number, $h->wasBoxWords()]);
        $this->assertSame('hold', $this->updates()[0]['message_blocked']);
        // an order without boxes yet can be held too
        $none = $this->order($ana, [], ['status' => 'packages_complete']);
        $q = $this->photo($none);
        $this->postJson("/admin/orders/{$none->id}/box-photos/holds", ['reason' => 'otro', 'photo_ids' => [$q->id]])->assertStatus(201)->assertJsonPath('hold.box_number', null);
        $this->bill($none, ['Large']);
        $this->assertSame(1, $q->fresh()->box_number);
    }

    public function test_one_mail_per_hold_tried_again_when_it_fails(): void
    {
        $o = $this->order($this->customer('Ana <b>López</b>'), ['Large', 'Small']);
        $p = $this->photo($o, 2);
        $this->postJson("/admin/orders/{$o->id}/box-photos/holds", ['reason' => 'baterias', 'note' => 'power bank', 'photo_ids' => [$p->id]])->assertStatus(201);
        $manager = app(\Illuminate\Mail\MailManager::class, ['app' => $this->app]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        $this->artisan('boxly:box-hold-mails')->assertFailed();
        $this->assertSame('failed', OrderBoxHold::first()->email_status);
        Mail::swap(new \Illuminate\Support\Testing\Fakes\MailFake($manager));
        $this->artisan('boxly:box-hold-mails')->assertSuccessful();
        Mail::assertNothingSent(); // not every minute
        $this->later(11);
        $this->artisan('boxly:box-hold-mails')->assertSuccessful();
        $this->artisan('boxly:box-hold-mails')->assertSuccessful();
        Mail::assertSent(BoxHoldMail::class, 1);
        Mail::assertSent(BoxHoldMail::class, function (BoxHoldMail $m) use ($o) {
            $html = $m->render();
            foreach (['Revisar: puede que no se pueda enviar', $o->order_number, 'Caja 2, Small 42x27x32', 'Baterías', 'power bank', "https://boxly.test/app/admin/orders/{$o->id}#fotos", 'Ana &lt;b&gt;'] as $words) $this->assertStringContainsString($words, $html);
            $this->assertStringNotContainsString('box-photos/2026', $html, 'no photo and no link to its file');

            return $m->hasTo('contact@boxly.mx');
        });
        $this->assertSame(['sent', 2], [OrderBoxHold::first()->email_status, OrderBoxHold::first()->email_attempts]);
        // another run has it, or it was cut off an hour ago
        DB::table('order_box_holds')->update(['email_status' => 'sending', 'email_claimed_at' => now()]);
        $this->artisan('boxly:box-hold-mails');
        Mail::assertSent(BoxHoldMail::class, 1);
        $this->later(61);
        $this->artisan('boxly:box-hold-mails');
        Mail::assertSent(BoxHoldMail::class, 2);
    }
}
