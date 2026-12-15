<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * box_size holds the Stripe box product's type, and the box line grew past the five first sizes (Reduced Medium, Extended,
 * Jumbo). As an ENUM, billing a Reduced Medium failed with "Data truncated for column 'box_size'" (plan #17 box 3, 2026-12-15).
 * A plain string takes any box product; the existing values stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_boxes', fn (Blueprint $t) => $t->string('box_size', 50)->change());
        Schema::table('orders', fn (Blueprint $t) => $t->string('box_size', 50)->nullable()->change());
    }

    public function down(): void
    {
        // no way back to the ENUM once other sizes are stored
    }
};
