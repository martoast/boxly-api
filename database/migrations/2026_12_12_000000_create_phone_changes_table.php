<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's WhatsApp / phone number is never overwritten silently (2026-12-12: a shopper asked the AI chat to "update my
 * file" with his Mexican WhatsApp and it could not). Every change of users.phone — from the chat, the profile or the admin —
 * leaves a row: the old number, the new one, where it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('old_phone', 25)->nullable();
            $table->string('new_phone', 25)->nullable();
            $table->string('source', 20)->default('profile'); // ai_chat | profile | admin
            $table->unsignedBigInteger('changed_by')->nullable(); // the signed-in user who made it
            $table->unsignedBigInteger('conversation_id')->nullable(); // the chat, when it came from one (no FK: chats can be deleted)
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_changes');
    }
};
