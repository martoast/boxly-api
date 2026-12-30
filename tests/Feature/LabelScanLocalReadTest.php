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
        foreach (['2026_04_29_000007_add_team_to_users.php', '2026_10_07_000000_create_label_scans_table.php', '2026_04_30_000000_create_personal_access_tokens_table.php', '2026_10_09_000000_add_warehouse_locations.php', '2026_11_25_000000_add_customer_match_to_label_scans.php', '2026_11_25_010000_add_cleared_at_to_label_scans.php', '2026_12_09_000000_label_match_confidence.php', '2026_12_13_000000_add_timing_to_label_scans.php'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}", '--force' => true]);
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('orders')) { // orders_for_label_match: the label matcher counts a customer's orders
            \Illuminate\Support\Facades\Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        }
        Storage::fake('spaces');
    }

    private ?User $admin = null;

    private function upload(array $packages, array $extra = [])
    {
        return $this->actingAs($this->admin ??= User::factory()->createQuietly(['role' => 'admin']))->post('/admin/label-scans', ['location' => 'san_diego', 'batch' => 'b',
            'image' => UploadedFile::fake()->createWithContent('l.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==')),
            'packages' => json_encode($packages)] + $extra, ['Accept' => 'application/json']);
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
        [$used, $m] = CustomerNameMatch::pickName(['name' => 'Polet Mata Flores', 'name_lines' => [$l('Ana Ruiz Lopez', 'barcode_2d')]]);
        $this->assertSame(['Ana Ruiz Lopez', 'matched', $ana->id, '2d'], [$used, $m['status'], $m['user_id'], $m['why']], 'the 2D name wins');
        $this->assertSame('ambiguous', CustomerNameMatch::pickName(['name' => 'SAN YSIDRO', 'name_lines' => [$l('Polet Mata Flores'), $l('Ana Ruiz Lopez')]])[1]['status'], 'two customers across lines: ask');
        $this->assertSame(['matched', $polet->id, 'name'], array_values(array_intersect_key(CustomerNameMatch::pickName(['name' => 'BOXLY Polet Mata Flores'])[1], array_flip(['status', 'user_id', 'why'])))); 
    }

    public function test_three_tiers_and_a_person_confirmed_name_becomes_sure(): void
    {
        $jose = User::factory()->createQuietly(['role' => 'customer', 'name' => 'José Fernando García Menéndez', 'street' => 'Av. Revolución', 'postal_code' => '22000']); // a real account
        $l = fn ($t) => [['text' => $t, 'score' => 0.9, 'source' => 'ocr_anchor']];
        // only José fits, but not strictly (second given name): LIKELY — a suggestion for the card, never the owner
        $r = $this->upload([['tracking_number' => '1Z0101', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => $l('BOXLY Fernando Garcia')]])->assertCreated();
        $this->assertSame(['likely', null, $jose->id, 'suggested'], [$r->json('data.0.match_status'), $r->json('data.0.user_id'), $r->json('data.0.suggested_user_id'), $r->json('data.0.match_why')]);
        $first = $r->json('data.0.id');
        $feed = $this->actingAs($this->admin)->getJson('/label-scans/arrivals?since=' . urlencode(now()->subHour()->toIso8601String()))->json('data.unmatched');
        $this->assertSame(['id' => $jose->id, 'name' => 'José Fernando García Menéndez'], $feed[0]['likely_customer'], 'Erick is asked to confirm José');
        $this->actingAs($this->admin)->postJson("/admin/label-scans/{$first}/candidates")->assertJsonPath('data.0.id', $jose->id);
        // a person confirms it: the name is remembered, the next label with it is SURE
        $this->actingAs($this->admin)->putJson("/admin/label-scans/{$first}", ['user_id' => $jose->id])->assertOk();
        $r = $this->upload([['tracking_number' => '1Z0102', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => $l('BOXLY Fernando Garcia')]])->assertCreated();
        $this->assertSame(['matched', $jose->id, 'alias'], [$r->json('data.0.match_status'), $r->json('data.0.user_id'), $r->json('data.0.match_why')]);
        // a second Fernando Garcia signs up with an EMPTY account (no orders, no address): José, the real account, keeps the name
        $guevara = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Fernando Antonio Guevara Garcia']);
        app()->forgetInstance('customer-finder.at'); // createQuietly fires no model events
        $r = $this->upload([['tracking_number' => '1Z0106', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => $l('BOXLY Fernando Garcia')]])->assertCreated();
        $this->assertSame(['matched', $jose->id], [$r->json('data.0.match_status'), $r->json('data.0.user_id')]);
        // …but once he is a real customer too (an address), the remembered name is a question again
        $guevara->forceFill(['street' => 'Calle 1', 'postal_code' => '22000'])->saveQuietly();
        \Illuminate\Support\Facades\DB::table('users')->where('id', $guevara->id)->update(['updated_at' => now()->addSecond()]);
        app()->forgetInstance('customer-finder.at');
        $r = $this->upload([['tracking_number' => '1Z0103', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => $l('BOXLY Fernando Garcia')]])->assertCreated();
        $this->assertSame(['ambiguous', null], [$r->json('data.0.match_status'), $r->json('data.0.user_id')]);
        // …until people have confirmed it for José 3 times (and never for the other): then it is his again, without a tap
        $ask = $r->json('data.0.id');
        $this->actingAs($this->admin)->putJson("/admin/label-scans/{$ask}", ['user_id' => $jose->id])->assertOk(); // 2nd confirmation
        $r = $this->upload([['tracking_number' => '1Z0104', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => $l('BOXLY Fernando Garcia')]])->assertCreated();
        $this->assertSame('ambiguous', $r->json('data.0.match_status'), 'two confirmations are not enough');
        $this->actingAs($this->admin)->putJson('/admin/label-scans/' . $r->json('data.0.id'), ['user_id' => $jose->id])->assertOk(); // 3rd
        $r = $this->upload([['tracking_number' => '1Z0105', 'recipient_name' => 'BOXLY Fernando Garcia', 'name_lines' => $l('BOXLY Fernando Garcia')]])->assertCreated();
        $this->assertSame(['matched', $jose->id, 'alias'], [$r->json('data.0.match_status'), $r->json('data.0.user_id'), $r->json('data.0.match_why')]);
    }

    public function test_a_name_given_to_two_customers_or_one_word_is_never_sure(): void
    {
        $a = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Lupita Ley Velasco']);
        $b = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Guadalupe Ley Soto']);
        \App\Models\LabelNameAlias::remember('BOXLY Lupe Ley', $a->id);
        \App\Models\LabelNameAlias::remember('BOXLY Lupe Ley', $b->id);
        \App\Models\LabelNameAlias::remember('BOXLY Lupe', $a->id); // one word: not remembered
        $this->assertSame('ambiguous', CustomerNameMatch::labelMatch('Lupe Ley')['status']);
        $this->assertSame(0, \App\Models\LabelNameAlias::where('name_key', 'lupe')->count());
    }

    public function test_rotations_are_tried_until_one_names_a_customer(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        $l = fn ($t) => ['text' => $t, 'score' => 0.5, 'source' => 'ocr_anchor'];
        $r = $this->upload([['tracking_number' => '1Z0201', 'recipient_name' => 'NWSDMA', 'passes' => [
            ['name' => 'NWSDMA', 'name_lines' => [$l('NWSDMA')]],                        // 0°: looks like a name, names nobody
            ['name' => 'BOXLY POLET MATA FLORES', 'name_lines' => [$l('BOXLY POLET MATA FLORES')]], // 90°
        ]]], ['timing' => ['read_ms' => 2400, 'first_priority' => 1]])->assertCreated();
        $this->assertSame(['matched', $polet->id, 'BOXLY POLET MATA FLORES'], [$r->json('data.0.match_status'), $r->json('data.0.user_id'), $r->json('data.0.recipient_name')]);
        // which rotation named her is kept with the timing (2026-12-18: would stopping after the first read change the name?)
        $this->assertSame(['read_ms' => 2400, 'first_priority' => 1, 'match_pass' => 1, 'passes_sent' => 2], \App\Models\LabelScan::find($r->json('data.0.id'))->timing);
    }

    public function test_b2_tiers_anchor_first_then_whole_label_must_agree(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores']);
        $ana = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Ana Ruiz Lopez']);
        $l = fn ($t, $s) => ['text' => $t, 'score' => 0.5, 'source' => $s];
        $lines = [$l('NWSDMA', 'to_anchor')];
        for ($i = 0; $i < 10; $i++) $lines[] = $l("FILLER $i TEXT", 'full_label');
        $lines[] = $l('BOXLY Polet Mata Flores', 'full_label'); // past position 8: still found
        $this->assertSame([$polet->id, 'matched'], [CustomerNameMatch::pickName(['name_lines' => $lines])[1]['user_id'], CustomerNameMatch::pickName(['name_lines' => $lines])[1]['status']]);
        $lines[] = $l('Ana Ruiz Lopez', 'full_label'); // the whole label names two people: ask
        $this->assertSame('ambiguous', CustomerNameMatch::pickName(['name_lines' => $lines])[1]['status']);
        // an anchor line that names someone decides before the whole label
        $this->assertSame($ana->id, CustomerNameMatch::pickName(['name_lines' => [$l('Ana Ruiz Lopez', 'prefix_line'), $l('Polet Mata Flores', 'full_label')]])[1]['user_id']);
    }

    public function test_match_text_says_what_the_upload_would_decide_and_saves_nothing(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores', 'phone' => '+526641234567']);
        $before = LabelScan::count();
        $r = $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->postJson('/admin/label-scans/match-text', ['passes' => [
            ['name' => 'NWSDMA', 'name_lines' => [['text' => 'NWSDMA', 'source' => 'to_anchor']]],
            ['name' => 'BOXLY POLET MATA FLORES', 'name_lines' => [['text' => 'BOXLY POLET MATA FLORES', 'source' => 'prefix_line']]],
        ]])->assertOk();
        $r->assertJsonPath('data.status', 'matched')->assertJsonPath('data.customer.id', $polet->id)->assertJsonPath('data.line', 'BOXLY POLET MATA FLORES');
        $this->assertStringNotContainsString('6641234567', $r->getContent());
        $this->assertSame($before, LabelScan::count());
    }

    public function test_reader_model_is_private_and_staff_only(): void
    {
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/label-scans/reader-model', ['name' => 'rec.onnx', 'file' => UploadedFile::fake()->createWithContent('rec.onnx', 'ONNXBYTES')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.sha256', hash('sha256', 'ONNXBYTES'));
        $this->assertSame('private', Storage::disk('spaces')->getVisibility('label-reader/rec.onnx'));
        $this->assertSame('ONNXBYTES', $this->actingAs($admin)->get('/admin/label-scans/reader-model/rec.onnx')->assertOk()->streamedContent());
        $this->actingAs($admin)->get('/admin/label-scans/reader-model/evil.php')->assertNotFound();
        $this->actingAs(User::factory()->createQuietly(['role' => 'customer']))->get('/admin/label-scans/reader-model/rec.onnx')->assertForbidden();
    }

    public function test_held_rows_say_why_and_who(): void
    {
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores', 'phone' => '+526641234567']);
        $l = [['text' => 'BOXLY POLET MATA FLORES', 'score' => 0.9, 'source' => 'prefix_line']];
        $this->upload([
            ['tracking_number' => '1Z0476YW0311547859', 'carrier' => 'ups', 'recipient_name' => 'BOXLY POLET MATA FLORES', 'name_lines' => $l, 'barcodes' => [], 'needs_check' => true], // printed
            ['tracking_number' => null, 'recipient_name' => 'BOXLY POLET MATA FLORES', 'name_lines' => $l, 'needs_check' => true], // nothing
        ])->assertCreated();
        $held = $this->actingAs($this->admin)->getJson('/label-scans/arrivals?since=' . urlencode(now()->subHour()->toIso8601String()))->json('data.needs_check');
        $this->assertSame([['printed_tracking', $polet->id, 'Polet Mata Flores'], ['no_tracking', $polet->id, 'Polet Mata Flores']],
            array_map(fn ($h) => [$h['needs_check_reason'], $h['customer']['id'], $h['customer']['name']], $held));
    }

    public function test_one_person_with_two_accounts_gets_the_main_one_different_people_are_asked(): void
    {
        $old = User::factory()->createQuietly(['role' => 'customer', 'name' => 'SANDRA CASAS', 'phone' => '+526641117719']);
        $new = User::factory()->createQuietly(['role' => 'customer', 'name' => 'SANDRA CASAS', 'phone' => '6641117719']);
        \DB::table('orders')->insert(array_map(fn ($i) => ['user_id' => $old->id, 'order_number' => "S{$i}", 'status' => 'shipped', 'created_at' => now(), 'updated_at' => now()], range(1, 3)));
        $this->assertSame(['matched', $old->id, 'same_person'], array_values(array_intersect_key(CustomerNameMatch::labelMatch('BOXLY SANDRA CASAS'), array_flip(['status', 'user_id', 'why']))));
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'Erick Gómez', 'phone' => '+526640001616']);
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'Erick Gomez', 'phone' => '+526640009056']);
        app()->forgetInstance('customer-finder.at'); // createQuietly fires no model events
        $this->assertSame('ambiguous', CustomerNameMatch::labelMatch('BOXLY Erick Gomez')['status'], 'two people, two phones: ask');
    }

    public function test_a_store_name_is_never_a_customer_even_if_it_was_remembered(): void
    {
        $u = User::factory()->create(['role' => 'customer', 'name' => 'Karla Modelo Prueba']);
        \App\Models\LabelNameAlias::remember('ULTA BEAUTY', $u->id);
        $this->assertDatabaseCount('label_name_aliases', 0);
        \App\Models\LabelNameAlias::create(['name_key' => 'ulta beauty', 'user_id' => $u->id, 'count' => 3, 'last_seen_at' => now()]); // from before
        $this->assertNull(\App\Services\CustomerNameMatch::labelMatch('Ulta Beauty')['user_id']);
        \App\Models\LabelNameAlias::remember('KARLITA MODELITO', $u->id);
        $this->assertSame($u->id, \App\Services\CustomerNameMatch::labelMatch('Karlita Modelito')['user_id']);
    }
}
