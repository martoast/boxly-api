<?php

namespace Tests\Feature;

use App\Jobs\ProcessCampaignBatchJob;
use App\Mail\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\EmailCampaign;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\LiveShoppingTestCase;

/** The campaign to who came in and never bought (2026-12-31), and the way out of campaign mail. Made-up people only. */
class CampaignNeverBoughtTest extends LiveShoppingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_03_03_000000_create_email_campaigns_tables', '2026_11_17_000000_add_scheduled_at_to_email_campaigns', '2026_12_31_000000_add_marketing_opt_out_at_to_users'] as $m) {
            $this->artisan('migrate', ['--path' => "database/migrations/{$m}.php", '--force' => true]);
        }
        foreach (['orders' => ['user_id', 'status', 'paid_at', 'deposit_paid_at'], 'order_items' => ['order_id', 'arrived'], 'purchase_requests' => ['user_id', 'status', 'paid_at', 'deposit_paid_at'], 'label_scans' => ['user_id']] as $table => $columns) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) use ($columns) { $t->id(); foreach ($columns as $c) $t->string($c)->nullable(); $t->timestamps(); });
        }
        Queue::fake();
        Mail::fake();
    }

    private function person(string $name): User
    {
        return User::factory()->createQuietly(['role' => 'customer', 'name' => $name, 'email' => "{$name}@example.test"]);
    }

    private function campaign(): EmailCampaign
    {
        $by = User::factory()->createQuietly(['role' => 'admin']);

        return EmailCampaign::create(['created_by' => $by->id, 'name' => 'n', 'subject' => 's', 'body' => 'Hola', 'audience' => 'no_orders', 'batch_size' => 50, 'batch_delay_seconds' => 60]);
    }

    public function test_only_who_never_bought_and_has_nothing_going_on(): void
    {
        $order = fn ($u, $more) => DB::table('orders')->insertGetId($more + ['user_id' => $u->id, 'status' => 'collecting']);
        $this->person('nothing');
        $order($this->person('empty'), []);
        $order($this->person('cancelled'), ['status' => 'cancelled']);
        $order($this->person('paid'), ['status' => 'delivered', 'paid_at' => now()]);
        $order($this->person('deposit'), ['deposit_paid_at' => now()]);
        $order($this->person('owes'), ['status' => 'awaiting_payment']);
        DB::table('order_items')->insert(['order_id' => $order($this->person('arrived'), []), 'arrived' => 1]);
        DB::table('label_scans')->insert(['user_id' => $this->person('package')->id]);
        DB::table('purchase_requests')->insert(['user_id' => $this->person('bought')->id, 'status' => 'purchased']);
        DB::table('purchase_requests')->insert(['user_id' => $this->person('asked')->id, 'status' => 'quoted']);
        $this->person('out')->forceFill(['marketing_opt_out_at' => now()])->saveQuietly();

        $c = $this->campaign();
        $this->actingAs(User::find($c->created_by))->getJson("/admin/campaigns/{$c->id}/preview-recipients")->assertOk()->assertJsonPath('data.total', 4);
        $this->postJson("/admin/campaigns/{$c->id}/start")->assertOk();
        $this->assertEqualsCanonicalizing(['nothing', 'empty', 'cancelled', 'asked'], CampaignRecipient::pluck('email')->map(fn ($e) => strtok($e, '@'))->all());
    }

    public function test_opening_the_link_changes_nothing_and_saying_yes_stops_the_mail(): void
    {
        $u = $this->person('ana');
        $c = $this->campaign();
        $this->actingAs(User::find($c->created_by))->postJson("/admin/campaigns/{$c->id}/start")->assertOk();
        $r = CampaignRecipient::first();
        $html = (new CampaignEmail($c, $r))->render();
        $this->assertStringContainsString("/campaign/unsubscribe/{$r->tracking_token}", $html);
        $this->assertStringContainsString($r->tracking_token, (new CampaignEmail($c, $r))->headers()->text['List-Unsubscribe']);

        $this->get("/campaign/unsubscribe/{$r->tracking_token}")->assertOk()->assertSee('dejar de recibirlos');
        $this->assertNull($u->fresh()->marketing_opt_out_at);
        $this->post("/campaign/unsubscribe/{$r->tracking_token}", ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('Listo');
        $this->assertNotNull($u->fresh()->marketing_opt_out_at);
        $this->post('/campaign/unsubscribe/nobody')->assertOk();

        (new ProcessCampaignBatchJob($c->id))->handle();
        Mail::assertNothingSent();
        $this->assertSame('unsubscribed', $r->fresh()->error_message);
    }
}
