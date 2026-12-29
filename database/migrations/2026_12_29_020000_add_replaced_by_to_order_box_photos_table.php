<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Volver a tomar" (Alex, 2026-12-29): the photo that took this one's place. Both stay; this one is also soft-deleted. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_box_photos', function (Blueprint $table) {
            $table->unsignedBigInteger('replaced_by_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_box_photos', function (Blueprint $table) {
            $table->dropColumn('replaced_by_id');
        });
    }
};
