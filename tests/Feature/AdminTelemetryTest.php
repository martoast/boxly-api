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
        foreach (['label_scans', 'order_status_events', 'orders', 'purchase_requests'] as $t) Schema::dropIfExists($t);
        Schema::create('purchase_requests', function (Blueprint $t) { $t->id(); $t->foreignId('user_id'); $t->timestamp('paid_at')->nullable(); $t->timestamps(); });
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id'); $t->string('status')->default('collecting'); $t->string('order_type')->nullable();
            $t->decimal('box_price', 10, 2)->nullable(); $t->timestamp('paid_at')->nullable(); $t->timestamps();
        });
        foreach (['2026_07_22_000000_create_order_status_events_table', '2026_10_07_000000_create_label_scans_table', '2026_10_09_000000_add_warehouse_locations', '2026_11_25_000000_add_customer_match_to_label_scans',
            '2026_11_25_010000_add_cleared_at_to_label_scans', '2026_12_09_000000_label_match_confidence', '2026_12_13_000000_add_timing_to_label_scans', '2026_12_19_000000_create_site_visits_table', '2026_12_19_010000_create_site_events_and_first_touch', '2026_12_20_000000_create_meta_ads_tables', '2026_12_20_010000_add_contact_name_to_meta_ad_referrals', '2026_12_20_020000_bot_link_tracking'] as $m) {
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

    public function test_visitors_from_the_sites_page_views(): void
    {
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 350.0';
        $mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
        $hit = fn (array $b) => $this->postJson('/track/visit', $b + ['session_id' => 's-' . $b['visitor_id'], 'country' => 'mx'])->assertNoContent();
        // an Instagram ad visitor on an iPhone, who then signs up
        $hit(['visitor_id' => 'v1', 'path' => '/?utm_source=ig&fbclid=x', 'is_landing' => true, 'utm_source' => 'ig', 'click' => 'fbclid', 'referrer' => 'https://l.instagram.com/', 'ua' => $iphone]);
        $this->travel(10)->minutes();
        $ana = User::factory()->createQuietly(['role' => 'customer']);
        $hit(['visitor_id' => 'v1', 'path' => '/app', 'referrer' => 'https://boxly.mx/', 'ua' => $iphone, 'user_id' => $ana->id]);
        // a Google visitor on a Mac, and a bot
        $hit(['visitor_id' => 'v2', 'path' => '/precios', 'is_landing' => true, 'referrer' => 'https://www.google.com.mx/', 'ua' => $mac]);
        $hit(['visitor_id' => 'v3', 'path' => '/', 'is_landing' => true, 'ua' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
        // staff browsing is left out
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $hit(['visitor_id' => 'v4', 'path' => '/', 'is_landing' => true, 'ua' => $mac, 'user_id' => $admin->id]);

        $this->assertSame(4, \App\Models\SiteVisit::count(), 'the bot is not stored');
        $this->assertSame(['instagram', 'mobile', 'iOS', 'Instagram', 'MX', '/'], array_values(\App\Models\SiteVisit::first()->only(['source', 'device', 'os', 'browser', 'country', 'path'])));
        $v = $this->actingAs($admin)->getJson('/admin/telemetry')->assertOk()->json('data.visitors');
        $this->assertSame([2, 3], [$v['visitors'], $v['views']]);
        $this->assertSame(['instagram' => [1, 1], 'google' => [1, 0]], collect($v['sources'])->mapWithKeys(fn ($s) => [$s['source'] => [$s['visitors'], $s['signups']]])->all());
        $this->assertSame(['mobile' => 1, 'desktop' => 1], $v['devices']);
    }

    public function test_events_first_touch_and_the_new_sections(): void
    {
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari/604.1';
        $view = fn (array $b) => $this->postJson('/track/visit', $b + ['session_id' => 's1', 'ua' => $iphone])->assertNoContent();
        $event = fn (array $b) => $this->postJson('/track/event', $b + ['visitor_id' => 'v1', 'session_id' => 's1', 'ua' => $iphone])->assertNoContent();
        // a TikTok visitor lands, starts the sign-up, fails once on the email, then signs up
        $view(['visitor_id' => 'v1', 'path' => '/', 'is_landing' => true, 'utm_source' => 'tiktok', 'utm_campaign' => 'dic-promo']);
        $view(['visitor_id' => 'v1', 'path' => '/register']);
        $event(['name' => 'signup_started', 'path' => '/register']);
        $event(['name' => 'signup_failed', 'path' => '/register', 'props' => ['fields' => ['email']]]);
        $event(['name' => 'signup_submitted', 'path' => '/register']);
        $event(['name' => 'not_a_known_event']); // dropped
        $event(['name' => 'js_error', 'path' => '/app', 'props' => ['message' => 'x is undefined', 'Bad Key' => 1]]);
        $event(['name' => 'page_perf', 'path' => '/', 'props' => ['load_ms' => 2400, 'ttfb_ms' => 300]]);
        $event(['name' => 'pay_clicked', 'path' => '/app/orders/1']);
        $event(['name' => 'home_click', 'path' => '/app', 'props' => ['door' => 'ai_search']]);
        $event(['name' => 'home_click', 'path' => '/app', 'props' => ['door' => 'ai_search']]);
        $event(['name' => 'tutorial_opened', 'path' => '/app', 'props' => ['loom' => 'x']]);
        $event(['name' => 'tutorial_closed', 'path' => '/app', 'props' => ['loom' => 'x', 'seconds' => 75]]);
        $ana = User::factory()->createQuietly(['role' => 'customer']);
        $view(['visitor_id' => 'v1', 'path' => '/app', 'user_id' => $ana->id]);
        $this->assertSame(['tiktok', 'dic-promo', '/'], array_values($ana->fresh()->only(['first_source', 'first_campaign', 'first_landing'])));
        // never overwritten by a later browser
        $view(['visitor_id' => 'v9', 'path' => '/precios', 'is_landing' => true, 'referrer' => 'https://www.google.com/', 'user_id' => $ana->id]);
        $this->assertSame('tiktok', $ana->fresh()->first_source);
        $this->assertSame(10, \App\Models\SiteEvent::count(), 'the unknown name is not stored');
        $this->assertSame(['message' => 'x is undefined'], \App\Models\SiteEvent::where('name', 'js_error')->first()->props);

        $d = $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->getJson('/admin/telemetry')->assertOk()->json('data');
        $this->assertSame([['source' => 'tiktok', 'signups' => 1, 'paid_box' => 0]], $d['acquisition']['sources']);
        $f = $d['signup_funnel'];
        $this->assertSame([2, 1, 1, 1, 1, ['email' => 1]], [$f['visitors'], $f['saw_register'], $f['started'], $f['submitted'], $f['failed'], $f['failed_fields']]);
        $this->assertSame([1, 1], [$d['engagement']['active_7d'], $d['engagement']['active_30d']]);
        $this->assertSame(1, $d['checkout']['pay_clickers']);
        $this->assertSame(['ai_search' => ['uses' => 2, 'people' => 1]], $d['features']['home']);
        $this->assertSame(['home_views' => 1, 'ended_on_home' => 0, 'next' => ['/precios' => 1]], $d['features']['from_home']);
        $this->assertEquals([1, 1, 75, 1, ['/app' => 1]], [$d['features']['tutorial']['uses'], $d['features']['tutorial']['people'], $d['features']['tutorial']['median_seconds'], $d['features']['tutorial']['watched_30s'], $d['features']['tutorial']['pages']]);
        $this->assertSame(1, $d['errors']['errors']);
        $this->assertEquals(2400, $d['errors']['perf']['mobile']['median_load_ms']);
    }

    public function test_meta_ads_from_suites_feeds(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $ana = User::factory()->createQuietly(['role' => 'customer', 'phone' => '+526641112233', 'created_at' => '2026-12-12 10:00:00']); // wrote, then signed up, then paid
        $beto = User::factory()->createQuietly(['role' => 'customer', 'phone' => '+526649998877', 'created_at' => '2026-01-01']);       // an old customer who wrote
        $caro = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Carolina Ibarra Soto', 'phone' => '+526645550000', 'created_at' => '2026-12-13']); // wrote on Messenger, then signed up
        DB::table('orders')->insert(['user_id' => $ana->id, 'status' => 'paid', 'order_type' => 'shipping', 'box_price' => 2400, 'paid_at' => '2026-12-15', 'created_at' => now(), 'updated_at' => now()]);
        $ad = ['ad_id' => '1202', 'ad_name' => 'Cajas Ad', 'adset_name' => 'Set', 'campaign_name' => 'Cajas Campaign'];
        $body = ['insights' => [$ad + ['date' => '2026-12-10', 'spend_mxn' => 150.5, 'impressions' => 5000, 'clicks' => 300, 'conversations_started' => 40],
                                $ad + ['date' => '2026-12-11', 'spend_mxn' => 100, 'impressions' => 4000, 'clicks' => 200, 'conversations_started' => 30]],
            'referrals' => [
                ['channel' => 'whatsapp', 'phone_e164' => '+52 664 111 2233', 'ad_id' => '1202', 'ad_name' => 'Cajas Ad', 'campaign_name' => 'Cajas Campaign', 'first_message_at' => '2026-12-11T18:00:00Z'],
                ['channel' => 'whatsapp', 'phone_e164' => '+526649998877', 'ad_id' => '1202', 'first_message_at' => '2026-12-11T19:00:00Z'],
                ['channel' => 'whatsapp', 'phone_e164' => '+526640000000', 'ad_id' => '1202', 'first_message_at' => '2026-12-11T20:00:00Z'], // not a Boxly account
                ['channel' => 'messenger', 'ad_id' => '1202', 'first_message_at' => '2026-12-11T20:00:00Z'], // nothing to match on: not kept
                ['channel' => 'messenger', 'ad_id' => '1202', 'contact_id' => 77, 'contact_name' => 'Carolina Ibarra Soto', 'first_message_at' => '2026-12-11T21:00:00Z'], // by name
                ['channel' => 'whatsapp', 'phone_e164' => '+526641230000', 'contact_id' => 88, 'ad_id' => '1202', 'first_message_at' => '2026-12-11T22:00:00Z'], // signs up with another phone, from the bot's link
            ]];
        $dani = User::factory()->createQuietly(['role' => 'customer', 'phone' => '+526649990000', 'created_at' => '2026-12-12 09:00:00']);
        $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari/604.1';
        $this->postJson('/track/visit', ['visitor_id' => 'vd', 'session_id' => 's', 'is_landing' => true, 'path' => '/register', 'utm_source' => 'whatsapp', 'utm_medium' => 'bot',
            'utm_campaign' => '1202', 'utm_content' => 'register', 'sc' => '88', 'ua' => $ua, 'user_id' => $dani->id])->assertNoContent();
        $this->assertSame(['whatsapp_bot', 'register', '88'], array_values(\App\Models\SiteVisit::where('visitor_id', 'vd')->first()->only(['source', 'utm_content', 'suite_contact'])));
        $this->actingAs($admin)->postJson('/admin/meta/ingest', $body)->assertOk()->assertJsonPath('referrals', 5);
        $this->actingAs($admin)->postJson('/admin/meta/ingest', $body)->assertOk(); // the same rows again change nothing
        $this->assertSame([2, 5], [DB::table('meta_ad_insights')->count(), DB::table('meta_ad_referrals')->count()]);
        $a = $this->actingAs($admin)->getJson('/admin/telemetry')->assertOk()->json('data.meta_ads.ads.0');
        $this->assertEquals(['Cajas Ad', 250.5, 9000, 500, 70, 5, 4, 3, 1],
            [$a['ad_name'], $a['spend'], $a['impressions'], $a['clicks'], $a['conversations'], $a['leads'], $a['accounts'], $a['signups'], $a['paid_box']]);
        $this->actingAs(User::factory()->createQuietly(['role' => 'customer']))->postJson('/admin/meta/ingest', $body)->assertForbidden();
    }

    public function test_estimator_answers_and_what_followed(): void
    {
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari/604.1';
        $est = fn (array $props, string $v = 'v1') => $this->postJson('/track/event', ['name' => 'estimate_made', 'visitor_id' => $v, 'path' => '/caja', 'ua' => $iphone, 'props' => $props])->assertNoContent();
        $est(['text' => '10 playeras y 3 sudaderas', 'items' => ['10× Playeras', '3× Sudaderas'], 'box' => 'M', 'boxes' => 1, 'pct' => 62, 'kg' => 4.1, 'source' => 'ai']);
        $est(['text' => 'asdf', 'error' => 'empty'], 'v2');
        // v1 signs up afterwards and pays a box
        $this->travel(1)->hours();
        $ana = User::factory()->createQuietly(['role' => 'customer']);
        $this->postJson('/track/visit', ['visitor_id' => 'v1', 'session_id' => 's', 'path' => '/app', 'ua' => $iphone, 'user_id' => $ana->id])->assertNoContent();
        DB::table('orders')->insert(['user_id' => $ana->id, 'status' => 'paid', 'order_type' => 'shipping', 'box_price' => 2400, 'paid_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(2)->hours();

        $e = $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->getJson('/admin/telemetry')->assertOk()->json('data.estimator');
        $this->assertSame([2, 2, 1, ['M' => 1], 1, 1], [$e['uses'], $e['people'], $e['failed'], $e['boxes'], $e['signed_up_after'], $e['paid_box_after']]);
        $this->assertSame(['empty', 'asdf'], [$e['recent'][0]['error'], $e['recent'][0]['text']]);
        $this->assertSame(['10 playeras y 3 sudaderas', ['10× Playeras', '3× Sudaderas'], 'M', 'ai'], [$e['recent'][1]['text'], $e['recent'][1]['items'], $e['recent'][1]['box'], $e['recent'][1]['source']]);
    }
}
