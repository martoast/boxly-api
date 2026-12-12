<?php

namespace Tests\Feature;

use App\Models\PhoneChange;
use App\Models\User;
use Tests\LiveShoppingTestCase;

/** The AI chat saves the signed-in customer's own WhatsApp (2026-12-12); every phone change keeps the old number. */
class PhoneChangeTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! \Illuminate\Support\Facades\Schema::hasTable('orders')) {
            \Illuminate\Support\Facades\Schema::create('orders', function ($t) { $t->id(); $t->foreignId('user_id'); $t->string('status')->nullable(); $t->decimal('amount_paid', 10, 2)->nullable(); $t->timestamps(); });
        }
    }

    public function test_the_chat_saves_the_customers_own_mexican_whatsapp_and_keeps_the_old_one(): void
    {
        $peter = User::factory()->createQuietly(['phone' => '+14349332022']);
        $this->actingAs($peter)->postJson('/me/phone', ['phone' => '+52 663 328 0350', 'conversation_id' => 1874])
            ->assertOk()->assertJsonPath('changed', true)->assertJsonPath('phone', '+526633280350')->assertJsonPath('old_phone', '+14349332022');
        $this->assertSame('+526633280350', $peter->fresh()->phone);
        $row = PhoneChange::where('user_id', $peter->id)->sole();
        $this->assertSame(['+14349332022', '+526633280350', 'ai_chat', $peter->id, 1874],
            [$row->old_phone, $row->new_phone, $row->source, $row->changed_by, $row->conversation_id]);
    }

    public function test_only_mx_or_us_ten_digit_numbers(): void
    {
        $u = User::factory()->createQuietly(['phone' => '+526641234567']);
        foreach (['12345', '+44 20 7946 0958', 'mi numero', '+52 663 328 03'] as $bad) {
            $this->actingAs($u)->postJson('/me/phone', ['phone' => $bad])->assertStatus(422)->assertJsonPath('error', 'invalid_phone');
        }
        $this->actingAs($u)->postJson('/me/phone', ['phone' => '(434) 933-2022'])->assertOk()->assertJsonPath('phone', '+524349332022'); // 10 digits = MX
        $this->actingAs($u)->postJson('/me/phone', ['phone' => '+1 434 933 2022'])->assertOk()->assertJsonPath('phone', '+14349332022');
        $this->assertSame(2, PhoneChange::where('user_id', $u->id)->count());
    }

    public function test_the_same_number_changes_nothing(): void
    {
        $u = User::factory()->createQuietly(['phone' => '+526633280350']);
        $this->actingAs($u)->postJson('/me/phone', ['phone' => '663 328 0350'])->assertOk()->assertJsonPath('changed', false);
        $this->assertSame(0, PhoneChange::count());
    }

    public function test_it_only_ever_touches_the_signed_in_account(): void
    {
        $me = User::factory()->createQuietly(['phone' => '+526641111111']);
        $other = User::factory()->createQuietly(['phone' => '+526642222222']);
        $this->actingAs($me)->postJson('/me/phone', ['phone' => '6649999999', 'user_id' => $other->id])->assertOk();
        $this->assertSame('+526642222222', $other->fresh()->phone);
        $this->assertSame('+526649999999', $me->fresh()->phone);
        $this->app['auth']->forgetGuards();
        $this->postJson('/me/phone', ['phone' => '6649999999'])->assertStatus(401);
    }

    public function test_an_admin_change_is_logged_too_and_shown_on_the_customer(): void
    {
        $c = User::factory()->createQuietly(['phone' => '+526641111111', 'role' => 'customer']);
        $c->phone = '+526643333333';
        $c->save(); // any change (profile, admin, a job) leaves a row
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $this->actingAs($admin)->getJson("/admin/customers/{$c->id}")->assertOk()
            ->assertJsonPath('data.phone_changes.0.old_phone', '+526641111111')->assertJsonPath('data.phone_changes.0.new_phone', '+526643333333');
    }
}
