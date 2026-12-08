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
}
