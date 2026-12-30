<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "¿Está todo aquí?" (Alex, 2026-12-29): a person said that the photos show everything that goes in this box. One row each time it is said; it
 * follows its box like the photos do (App\Services\BoxPhotos). Which photos are of the table and which of the packed box: order_box_photos.kind,
 * that was already there ('photo' = not said, every photo from before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_box_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('order_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('customer_name')->nullable();
            $table->unsignedInteger('box_number')->nullable(); // null: the order had no boxes yet, or it lost its box (was_box)
            $table->string('box_label')->nullable();
            $table->json('was_box')->nullable();
            $table->string('client_id', 100)->nullable()->unique();
            $table->dateTime('confirmed_at');
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->string('confirmed_by_name')->nullable();
            $table->string('source', 10)->default('app');      // app | pal: said to Suite's assistant
            $table->dateTime('undone_at')->nullable();         // all its photos were removed and others taken: it has to be said again
            $table->json('history')->nullable();               // what was added, removed or taken again AFTER it was said: when, who, which photo
            $table->timestamps();
            $table->index(['order_id', 'box_number']);
        });
        Schema::table('order_box_photo_settings', function (Blueprint $table) {
            $table->dateTime('ready_at')->nullable()->index(); // when the order's last box was finished: the customer's 30 minutes start here
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_box_checks');
        Schema::table('order_box_photo_settings', function (Blueprint $table) {
            $table->dropIndex(['ready_at']);
            $table->dropColumn('ready_at');
        });
    }
};
