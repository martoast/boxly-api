<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MATCH CONFIDENCE (Alex 2026-12-08: "it has to know which customer it is and when it can be confident").
 * label_scans.match_why = why the matcher decided (strict | alias | 2d | loose_only | partial_only | ambiguous | none).
 * label_name_aliases = what a PERSON confirmed a label name to be (card tap, Erick's assign): name_key → customer, count,
 * last_seen_at. An alias that always meant one customer, and that no other current customer could also be, is a sure match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('label_scans', function (Blueprint $table) {
            if (! Schema::hasColumn('label_scans', 'match_why')) $table->string('match_why', 20)->nullable()->after('match_status');
            // LIKELY: the one customer it could be, for a person to confirm (never the owner by itself)
            if (! Schema::hasColumn('label_scans', 'suggested_user_id')) $table->unsignedBigInteger('suggested_user_id')->nullable()->after('match_why');
        });
        if (! Schema::hasTable('label_name_aliases')) {
            Schema::create('label_name_aliases', function (Blueprint $table) {
                $table->id();
                $table->string('name_key', 191)->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedInteger('count')->default(1);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
                $table->unique(['name_key', 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('label_name_aliases');
        Schema::table('label_scans', function (Blueprint $table) {
            if (Schema::hasColumn('label_scans', 'match_why')) $table->dropColumn('match_why');
            if (Schema::hasColumn('label_scans', 'suggested_user_id')) $table->dropColumn('suggested_user_id');
        });
    }
};
