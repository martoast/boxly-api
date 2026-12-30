<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CustomerNameMatch;
use Illuminate\Support\Facades\DB;
use Tests\LiveShoppingTestCase;

/** customers/match (2026-12-08): sure matches only (phone, email, ONE name); otherwise candidates. Phones stored in E.164. */
class CustomerMatchTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_04_29_000007_add_team_to_users.php', '--force' => true]);
        if (! \Illuminate\Support\Facades\Schema::hasTable('orders')) {
            \Illuminate\Support\Facades\Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('order_number')->nullable(); $t->string('status')->nullable(); $t->decimal('amount_paid', 10, 2)->nullable(); $t->timestamps(); });
        }
    }

    private function people(): array
    {
        return [
            'polet' => User::factory()->createQuietly(['name' => 'Polet Mata Flores', 'phone' => '+526641234567', 'email' => 'polet@x.com']),
            'alma' => User::factory()->createQuietly(['name' => 'Alma Pauleth Castro Acosta', 'phone' => '+526649999999', 'email' => 'alma@x.com']),
            'maria1' => User::factory()->createQuietly(['name' => 'Maria Lopez', 'phone' => '+526641111111', 'email' => 'mariasanchezlopez@gmail.com']),
            'maria2' => User::factory()->createQuietly(['name' => 'Maria Lopez Garcia', 'phone' => '+526642222222', 'email' => 'mlg@x.com']),
        ];
    }

    private function match(array $q) { return $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->postJson('/admin/customers/match', $q); }

    public function test_a_typo_name_that_names_one_customer_is_a_match(): void
    {
        $p = $this->people();
        $this->match(['name' => 'Paulette Mataflores'])->assertOk()->assertJsonPath('match.id', $p['polet']->id)->assertJsonPath('match.why', 'name matches');
    }

    public function test_two_customers_with_the_name_are_candidates_not_a_match(): void
    {
        $p = $this->people();
        $r = $this->match(['name' => 'Maria Lopez'])->assertOk()->assertJsonPath('match', null);
        $ids = array_column($r->json('candidates'), 'id');
        $this->assertContains($p['maria1']->id, $ids);
        $this->assertContains($p['maria2']->id, $ids);
    }

    public function test_the_phone_decides_written_any_way_but_not_against_a_name_that_names_someone_else(): void
    {
        $p = $this->people();
        $this->match(['name' => 'Maria Lopez', 'phone' => '664 111 1111'])->assertOk()->assertJsonPath('match.id', $p['maria1']->id);
        $this->match(['phone' => '6649999999'])->assertOk()->assertJsonPath('match.id', $p['alma']->id);
        // Alma's phone with Polet's name: a question, never a match
        $this->match(['name' => 'Polet Mata Flores', 'phone' => '6649999999'])->assertOk()->assertJsonPath('match', null)->assertJsonCount(2, 'candidates');
        $this->match(['email' => 'POLET@x.com'])->assertOk()->assertJsonPath('match.id', $p['polet']->id);
        $this->match([])->assertStatus(422);
    }

    public function test_phones_are_saved_and_backfilled_in_e164(): void
    {
        $u = User::factory()->createQuietly(['phone' => '664 123 4567']);
        $this->assertSame('+526641234567', $u->fresh()->phone, 'normalized on save');
        $this->assertSame('+526641234567', CustomerNameMatch::normalizePhone('5216641234567'));
        $this->assertSame('+526641234567', CustomerNameMatch::normalizePhone('52 664 123 4567'));
        $this->assertSame('+16195551234', CustomerNameMatch::normalizePhone('+1 (619) 555-1234'), 'a US number stays US');
        DB::table('users')->where('id', $u->id)->update(['phone' => '6641234567']); // an old raw row
        $this->artisan('boxly:normalize-phones')->expectsOutputToContain('1 phone(s) would change')->assertSuccessful();
        $this->assertSame('6641234567', DB::table('users')->where('id', $u->id)->value('phone'), 'a dry run writes nothing');
        $this->artisan('boxly:normalize-phones', ['--apply' => true])->assertSuccessful();
        $this->assertSame('+526641234567', DB::table('users')->where('id', $u->id)->value('phone'));
    }

    /** Suite's real corpus (Henry 2026-12-08): written → saved name. Misspellings pass; a different person never does. */
    public function test_the_written_name_rule_on_real_shapes(): void
    {
        $cases = [
            ['Jimena de la Crus', 'Ximena de la Cruz Jáuregui', true], ['Ximena Delacruz', 'Ximena de la Cruz Jáuregui', true],
            ['Marta Plasensia', 'Martha Plascencia Canela', true], ['Emanuel Cervates', 'Emmanuel Cervantes', true],
            ['Gustabo Milan', 'Gustavo Millan Gonzalez', true], ['Gustavo Mlilan', 'Gustavo Millan Gonzalez', true],
            ['Nahomi Morneo', 'Naomi Moreno', true], ['Guiyermo Ibara', 'Guillermo Ibarra', true],
            ['Carla Sofia Kintero', 'Karla Sofía Quintero', true], ['Karla Quintero', 'Karla Sofía Quintero', true],
            ['María del Rocío Campos', 'Maria del Rocío', true], ['BOXLY Fabiola Perez', 'Fabiola Pérez', true],
            ['Paulette Mataflores', 'Polet Mata Flores', true], ['Llesenia Belasquez', 'Yesenia Velázquez', true],
            ['Ana Ruiz', 'Ana Ríos', false], ['Jose Luis Ernandez', 'José Luis Fernández', false],
            ['Sofía Quintero', 'Karla Sofía Quintero', false], ['Lupita Ley', 'Guadalupe Ley Velasco', false],
            ['Maria Lopez', 'Mario Lopez', false], ['Alma Castro', 'Polet Mata Flores', false],
            ['Ana Ríos Campos', 'Ana Ruiz', false], ['Polet Mata Ruiz', 'Polet Mata Flores', false],
        ];
        foreach ($cases as [$written, $saved, $same]) {
            $this->assertSame($same, CustomerNameMatch::expectMatches(new User(['name' => $saved, 'email' => 'x@y.com']), ['name' => $written]), "{$written} → {$saved}");
        }
    }

    public function test_the_forgiving_customer_search(): void
    {
        $fab = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Fabiola Pérez', 'phone' => '+526641231940', 'email' => 'fabi@x.com']);
        $mich = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Michelle Fabila Perez', 'phone' => '+526649871940' . '', 'email' => 'm@x.com']);
        $polet = User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores', 'phone' => '+526641940222', 'email' => 'polet@x.com']);
        $all = User::where('role', 'customer')->get(['id', 'name', 'phone', 'email']);
        $this->assertSame($fab->id, CustomerNameMatch::search('fabyola peres', $all)[0], 'typos');
        $this->assertSame($fab->id, CustomerNameMatch::search('perez fabiola', $all)[0], 'any order, accents');
        $this->assertSame($polet->id, CustomerNameMatch::search('BOXLY mataflores', $all)[0], 'run-together surnames');
        $this->assertSame($fab->id, CustomerNameMatch::search('fab pe', $all)[0], 'starts of words; the exact-start customer first');
        $this->assertSame([$fab->id, $mich->id], array_slice(CustomerNameMatch::search('1940', $all), 0, 2), 'phone endings first');
        $this->assertSame($polet->id, CustomerNameMatch::search('1940', $all)[2], 'then phones that contain it');
        $this->assertSame([$polet->id], CustomerNameMatch::search('polet@', $all));
        $this->assertSame([], CustomerNameMatch::search('zzzz qqqq', $all));
        // the admin customer list finds a misspelling it used to miss, and still finds an exact one
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $ids = fn ($q) => array_column($this->actingAs($admin)->getJson('/admin/customers?search=' . urlencode($q))->assertOk()->json('data.data'), 'id');
        $this->assertContains($fab->id, $ids('fabyola'));
        $this->assertSame($fab->id, $ids('fabiola perez')[0], 'the best match is listed first, not the newest account');
        $this->assertContains($fab->id, $ids('perez fabiola'));
        $this->assertContains($polet->id, $ids('polet@x.com'));
    }

    public function test_the_finder_index_is_kept_as_an_opcache_file_per_customer_list(): void
    {
        config(['cache.default' => 'file']);
        $dir = storage_path('framework/cache');
        foreach (glob($dir . '/customer-finder-*.php') ?: [] as $f) @unlink($f);
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'Polet Mata Flores', 'street' => 'x', 'postal_code' => '1']);
        $a = \App\Services\CustomerFinder::shared();
        $this->assertSame('Polet Mata Flores', $a->rank('BOXLY POLET MATA FLORES')[0][1]['name']);
        $files = glob($dir . '/customer-finder-*.php');
        $this->assertCount(1, $files, 'written once');
        app()->forgetInstance('customer-finder.at'); app()->forgetInstance(app('customer-finder.key'));
        $this->assertSame('Polet Mata Flores', \App\Services\CustomerFinder::shared()->rank('polet mata')[0][1]['name'], 'read back from the file');
        User::factory()->createQuietly(['role' => 'customer', 'name' => 'Ana Ruiz Lopez']); // a new list → a new file
        app()->forgetInstance('customer-finder.at');
        $this->assertSame('Ana Ruiz Lopez', \App\Services\CustomerFinder::shared()->rank('ana ruiz')[0][1]['name']);
        $this->assertCount(2, glob($dir . '/customer-finder-*.php'));
        foreach (glob($dir . '/customer-finder-*.php') ?: [] as $f) @unlink($f);
    }

    public function test_match_many_answers_each_person_like_match_in_one_call(): void
    {
        $p = $this->people();
        $people = [['name' => 'Paulette Mataflores'], ['name' => 'Maria Lopez'], ['phone' => '6649999999'], []];
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $r = $this->actingAs($admin)->postJson('/admin/customers/match-many', ['people' => $people])->assertOk();
        $d = $r->json('data');
        $this->assertCount(4, $d);
        // each entry is what /match says for that person
        foreach ([0, 1, 2] as $i) {
            $one = $this->actingAs($admin)->postJson('/admin/customers/match', $people[$i])->json();
            $this->assertSame($one['match'], $d[$i]['match'], "person $i");
            $this->assertSame($one['candidates'], $d[$i]['candidates'], "person $i");
        }
        // a sure match brings the customer and their orders; no match brings neither
        $this->assertSame($p['polet']->id, $d[0]['customer']['customer']['id']);
        $this->assertSame([], $d[0]['orders']['data']);
        $this->assertNull($d[1]['customer']);
        $this->assertSame($p['alma']->id, $d[2]['customer']['customer']['id']);
        $this->assertSame('nothing_to_match', $d[3]['code']);
        // the customers are read once for the whole call, not once per person
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->actingAs($admin)->postJson('/admin/customers/match-many', ['people' => [['name' => 'Maria Lopez'], ['name' => 'Nobody Here'], ['email' => 'nope@x.com']]])->assertOk();
        $loads = collect(\Illuminate\Support\Facades\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "users" where "role" != ?'))->count();
        $this->assertSame(1, $loads);
        $this->actingAs($admin)->postJson('/admin/customers/match-many', ['people' => array_fill(0, 26, ['name' => 'x'])])->assertStatus(422);
    }

    public function test_a_name_somebody_else_has_whole_is_a_question(): void
    {
        $a = User::factory()->createQuietly(['name' => 'Fernando Antonio Prueba Garcia', 'phone' => '+526643333333', 'email' => 'fap@x.com']);
        $b = User::factory()->createQuietly(['name' => 'José Fernando García Ejemplo', 'phone' => '+526644444444', 'email' => 'jfg@x.com']);
        $r = $this->match(['name' => 'Fernando Garcia'])->assertOk()->assertJsonPath('match', null);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($r->json('candidates'), 'id'));
        $this->match(['name' => 'José Fernando García'])->assertJsonPath('match.id', $b->id);
        $this->match(['name' => 'Fernando Prueba'])->assertJsonPath('match.id', $a->id);
        $this->match(['name' => 'Fernando Garcia', 'phone' => '664 444 4444'])->assertJsonPath('match.id', $b->id);
    }

    public function test_a_phone_or_an_email_is_not_an_address(): void
    {
        $rule = new \App\Rules\RealAddress();
        $bad = fn (?string $v) => \Illuminate\Support\Facades\Validator::make(['a' => $v], ['a' => ['nullable', 'string', $rule]])->fails();
        foreach (['222 324 0918', '+52 (222) 324-0918', '72570', 'a@x.com', '12-3'] as $v) $this->assertTrue($bad($v), $v);
        foreach (['Calle Uno 12, Centro, Puebla, 72000', 'Av. Sur 5 #3', 'MZ 4 LT 5 Col. Sur', 'Ñandú 8', null, ''] as $v) $this->assertFalse($bad($v), (string) $v);
        $u = User::factory()->createQuietly(['name' => 'Con Direccion']);
        $this->actingAs(User::factory()->createQuietly(['role' => 'admin']))->putJson("/admin/customers/{$u->id}", ['full_address' => '222 324 0918'])->assertStatus(422)->assertJsonValidationErrors('full_address');
    }
}
