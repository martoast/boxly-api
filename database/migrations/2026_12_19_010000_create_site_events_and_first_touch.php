<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telemetry (Alex 2026-12-19: "use telemetry to answer questions your database cannot already answer"):
 *  - site_events: a short fixed list of named moments on boxly.mx (sign-up started / submitted / failed, pay clicked, WhatsApp
 *    clicked, box estimate, a page error, a slow page) — SiteEventController::NAMES;
 *  - users.first_*: where a customer first came from (the first page view of the browser they signed up on), for acquisition by
 *    source down to paid boxes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_events', function (Blueprint $t) {
            $t->id();
            $t->string('name', 40)->index();
            $t->string('visitor_id', 40)->index();
            $t->string('session_id', 40)->nullable();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('path', 255)->nullable();
            $t->string('device', 10)->nullable();
            $t->json('props')->nullable();
            $t->timestamp('created_at')->index();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->string('first_source', 40)->nullable();
            $t->string('first_campaign', 120)->nullable();
            $t->string('first_landing', 255)->nullable();
            $t->timestamp('first_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_events');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['first_source', 'first_campaign', 'first_landing', 'first_seen_at']));
    }
};
