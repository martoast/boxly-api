<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Page views on boxly.mx (Alex 2026-12-19: "track the visitors like Google Analytics — where they come from, mobile or desktop").
 * One row per page view, sent by the site's own server (it adds the country). No IP and no full user agent are kept: a random
 * visitor id the browser keeps, the session, the page, where the visit came from (referrer site, utm), device / OS / browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visits', function (Blueprint $t) {
            $t->id();
            $t->string('visitor_id', 40)->index();
            $t->string('session_id', 40);
            $t->boolean('is_landing')->default(false); // the first page of the session
            $t->string('path', 255);
            $t->string('referrer_host', 120)->nullable();
            $t->string('utm_source', 80)->nullable();
            $t->string('utm_medium', 80)->nullable();
            $t->string('utm_campaign', 120)->nullable();
            $t->string('source', 40); // what the admin groups by: google, facebook, instagram, tiktok, whatsapp, email, direct, other site…
            $t->string('device', 10); // mobile | tablet | desktop
            $t->string('os', 20)->nullable();
            $t->string('browser', 20)->nullable();
            $t->string('country', 2)->nullable();
            $t->string('region', 60)->nullable();
            $t->foreignId('user_id')->nullable()->index();
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_visits');
    }
};
