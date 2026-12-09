<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SHADOW READ (2026-12-08, Alex: drop OpenAI, but prove the local reader in the field first). Each scan's photo is also read by the
 * local label reader; its answer is kept here and NEVER acted on (arrivals / WhatsApp ignore it) until the shadow report shows
 * a week of 0 wrong customers. shadow_status = matched | ambiguous | none | failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('label_scans', function (Blueprint $table) {
            if (! Schema::hasColumn('label_scans', 'shadow_status')) {
                $table->string('shadow_name')->nullable();
                $table->unsignedBigInteger('shadow_customer_id')->nullable();
                $table->string('shadow_status', 16)->nullable()->index();
                $table->string('shadow_tracking')->nullable();
                $table->string('shadow_carrier', 40)->nullable();
                $table->unsignedInteger('shadow_ms')->nullable();
                $table->string('shadow_model', 60)->nullable();
                $table->timestamp('shadow_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('label_scans', function (Blueprint $table) {
            foreach (['shadow_name', 'shadow_customer_id', 'shadow_status', 'shadow_tracking', 'shadow_carrier', 'shadow_ms', 'shadow_model', 'shadow_at'] as $c) {
                if (Schema::hasColumn('label_scans', $c)) $table->dropColumn($c);
            }
        });
    }
};
