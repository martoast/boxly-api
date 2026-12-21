<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links Suite's lead bot sends (Alex 2026-12-20: those visits showed as "Directo"): ?utm_source=whatsapp|messenger&utm_medium=bot
 * &utm_campaign=<ad id | organic>&utm_content=<what the link is for>&sc=<Suite contact id>. The visit keeps utm_content / utm_term and
 * the Suite contact; a referral keeps its Suite contact id, so a visit and the account it signs up can be tied to the ad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_visits', function (Blueprint $t) {
            $t->string('utm_content', 80)->nullable()->after('utm_campaign');
            $t->string('utm_term', 120)->nullable()->after('utm_content');
            $t->string('suite_contact', 40)->nullable()->index()->after('utm_term');
        });
        Schema::table('meta_ad_referrals', fn (Blueprint $t) => $t->string('suite_contact_id', 40)->nullable()->index()->after('contact_name'));
    }

    public function down(): void
    {
        Schema::table('site_visits', fn (Blueprint $t) => $t->dropColumn(['utm_content', 'utm_term', 'suite_contact']));
        Schema::table('meta_ad_referrals', fn (Blueprint $t) => $t->dropColumn('suite_contact_id'));
    }
};
