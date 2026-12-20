<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Messenger leads have no phone or email: their profile name (matched only when exactly one customer is a sure match). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meta_ad_referrals', fn (Blueprint $t) => $t->string('contact_name', 255)->nullable()->after('email'));
    }

    public function down(): void
    {
        Schema::table('meta_ad_referrals', fn (Blueprint $t) => $t->dropColumn('contact_name'));
    }
};
