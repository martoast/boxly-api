<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta ads, from Suite's read-only feeds (Alex 2026-12-19: "when someone clicks from the ad … we can track that too"). Boxly's ads
 * are click-to-message (WhatsApp / Messenger): Meta tells Suite which ad a person wrote from; Boxly matches that person to an
 * account by phone or email.
 *  - meta_ad_insights: per ad per day — spend, impressions, clicks, conversations started
 *  - meta_ad_referrals: a person's first message from an ad (channel, phone / email, the ad)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_ad_insights', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('ad_id', 40);
            $t->string('ad_name', 255)->nullable();
            $t->string('adset_name', 255)->nullable();
            $t->string('campaign_name', 255)->nullable();
            $t->decimal('spend_mxn', 12, 2)->default(0);
            $t->unsignedInteger('impressions')->default(0);
            $t->unsignedInteger('clicks')->default(0);
            $t->unsignedInteger('conversations_started')->default(0);
            $t->timestamps();
            $t->unique(['date', 'ad_id']);
        });
        Schema::create('meta_ad_referrals', function (Blueprint $t) {
            $t->id();
            $t->string('channel', 20);
            $t->string('contact_key', 255); // phone_e164, else email: one row per person per ad
            $t->string('phone_e164', 20)->nullable()->index();
            $t->string('email', 255)->nullable()->index();
            $t->string('ad_id', 40)->index();
            $t->string('ad_name', 255)->nullable();
            $t->string('campaign_name', 255)->nullable();
            $t->string('headline', 255)->nullable();
            $t->timestamp('first_message_at');
            $t->timestamps();
            $t->unique(['channel', 'contact_key', 'ad_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_ad_referrals');
        Schema::dropIfExists('meta_ad_insights');
    }
};
