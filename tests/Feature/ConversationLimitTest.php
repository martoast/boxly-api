<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use Tests\LiveShoppingTestCase;

/**
 * A user keeps at most 10 chats (Alex 2026-10-05): a new chat deletes the least recently used one beyond the cap.
 *
 *   vendor/bin/phpunit tests/Feature/ConversationLimitTest.php
 */
class ConversationLimitTest extends LiveShoppingTestCase
{
    public function test_the_eleventh_chat_deletes_the_least_recently_used(): void
    {
        $owner = User::factory()->createQuietly();
        $other = User::factory()->createQuietly();
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $c = Conversation::create(['user_id' => $owner->id, 'title' => "chat {$i}", 'last_message_at' => now()->subDays(20 - $i)]);
            $c->messages()->create(['role' => 'user', 'content' => ['parts' => [['type' => 'text', 'text' => "hola {$i}"]]]]);
            $ids[] = $c->id;
        }
        // chat 0 is the oldest by creation, but chat 1 is the least recently USED
        Conversation::whereKey($ids[0])->update(['last_message_at' => now()->subHour()]);
        $theirs = Conversation::create(['user_id' => $other->id, 'title' => 'otro', 'last_message_at' => now()->subYears(2)]);

        $new = $this->actingAs($owner)->postJson('/conversations', ['title' => 'nuevo'])->assertCreated()->json('data.id');

        $left = Conversation::where('user_id', $owner->id)->pluck('id')->all();
        $this->assertCount(10, $left);
        $this->assertContains($new, $left);
        $this->assertContains($ids[0], $left, 'a recently used chat stays, however old');
        $this->assertNotContains($ids[1], $left, 'the least recently used chat leaves their list');
        // …but it is kept for the admin's review (Alex 2026-12-14), messages and all, marked why
        $gone = Conversation::withTrashed()->find($ids[1]);
        $this->assertNotNull($gone->deleted_at);
        $this->assertSame('limit', $gone->deleted_reason);
        $this->assertSame(1, \DB::table('conversation_messages')->where('conversation_id', $ids[1])->count(), 'its messages are kept');
        $this->assertNotNull(Conversation::find($theirs->id), 'another user\'s chats are never touched');
    }

    public function test_under_the_cap_nothing_is_deleted(): void
    {
        $owner = User::factory()->createQuietly();
        for ($i = 0; $i < 5; $i++) {
            Conversation::create(['user_id' => $owner->id, 'last_message_at' => now()->subDays($i)]);
        }
        $this->actingAs($owner)->postJson('/conversations', [])->assertCreated();
        $this->assertSame(6, Conversation::where('user_id', $owner->id)->count());
    }

    public function test_a_chat_the_customer_deletes_leaves_their_list_and_stays_in_admin_review(): void
    {
        $owner = User::factory()->createQuietly();
        $c = Conversation::create(['user_id' => $owner->id, 'title' => 'mug west elm', 'last_message_at' => now()]);
        $c->messages()->create(['role' => 'user', 'content' => ['parts' => [['type' => 'text', 'text' => 'quiero 2 tazas']]]]);

        $this->actingAs($owner)->deleteJson("/conversations/{$c->id}")->assertOk();
        // the customer: gone from their list, and the chat itself answers 404
        $this->actingAs($owner)->getJson('/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($owner)->getJson("/conversations/{$c->id}")->assertNotFound();
        // the admin: still in the review list and readable, marked deleted by the customer with the date
        $this->app['auth']->forgetGuards();
        $admin = User::factory()->createQuietly(['role' => 'admin']);
        $row = collect($this->actingAs($admin)->getJson('/admin/ai-search/conversations')->assertOk()->json('data.data'))->firstWhere('id', $c->id);
        $this->assertSame('customer', $row['deleted_reason']);
        $this->assertNotNull($row['deleted_at']);
        $this->actingAs($admin)->getJson("/admin/ai-search/thread/{$c->id}")->assertOk()
            ->assertJsonPath('data.deleted_reason', 'customer')->assertJsonPath('data.messages.0.content.parts.0.text', 'quiero 2 tazas');
    }
}
