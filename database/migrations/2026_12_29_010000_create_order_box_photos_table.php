<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BOX CONTENT PHOTOS (2026-12-29): evidence of what went into each box. A photo belongs to an ORDER and a BOX NUMBER (1..N), never to an
 * order_boxes id: those rows are deleted and recreated on every re-bill. Not order_arrival_images, which is what ARRIVED.
 *
 * order_id has NO foreign key, on purpose: orders are really deleted (by staff, by the customer, with the customer's account) and the
 * evidence must outlive them. The row keeps the id, the order's number and the customer, so it is still found by searching for them.
 * App\Services\BoxPhotos keeps box_number and order_id right while the order changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        /** What every row about a box keeps: its order (which may be gone) and its box, as it is and as it was. */
        $box = function (Blueprint $table) {
            $table->unsignedBigInteger('order_id');
            $table->string('order_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('customer_name')->nullable();
            $table->unsignedInteger('box_number')->nullable(); // null = no box assigned
            $table->string('box_label')->nullable();           // "Large 66x40x38", also after it lost its box
            $table->json('was_box')->nullable();               // the box it lost: {key, number, label, order_number, waiting}
            $table->index(['order_id', 'box_number']);
        };

        Schema::create('order_box_photos', function (Blueprint $table) use ($box) {
            $table->id();
            $box($table);
            $table->string('kind', 10)->default('photo');      // photos only for now; video later
            $table->json('box')->nullable();                   // the box WHEN ADDED: {name, sides, weight, total: boxes in the order}. Never rewritten
            $table->boolean('needs_check')->default(false);    // its box changed and a person has to say which one it is in
            $table->string('path');                            // the original, untouched
            $table->string('display_path')->nullable();        // a JPEG every browser and WhatsApp can show, without the place it was taken
            $table->string('thumb_path')->nullable();
            $table->string('mime', 40);
            $table->unsignedInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->char('sha256', 64);
            $table->string('client_id', 100)->unique();        // made by the phone: a resend never doubles a photo
            $table->dateTime('taken_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('source', 10)->default('app');      // app | pal | admin
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('uploaded_by_name')->nullable();    // who took it, when the key is shared (Suite says it)
            $table->string('uploaded_by_account')->nullable(); // the signed-in account's name that day: accounts are renamed and deleted
            $table->unsignedTinyInteger('copies_tried')->default(0); // times its JPEG could not be made (boxly:box-photo-copies tries again)
            $table->boolean('is_main')->default(false);        // "Foto principal": the one the customer's message carries
            $table->dateTime('hidden_at')->nullable();         // hidden from the customer
            $table->string('hidden_why', 20)->nullable();      // staff | hold (waiting for its hold) | devolver | retirado | otro (its hold's end)
            $table->unsignedBigInteger('hold_id')->nullable()->index(); // the open "no se puede enviar" it is in
            $table->json('history')->nullable();               // every move, delete, hide…: when, who, from where, to where
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // Per order: "No avisar al cliente", when its photos last changed (the message waits from then), and the boxes it had when they
        // were cleared, so that its photos find them when it is billed again.
        Schema::create('order_box_photo_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->primary();
            $table->dateTime('message_blocked_at')->nullable();
            $table->unsignedBigInteger('message_blocked_by')->nullable();
            $table->string('message_blocked_by_name')->nullable();
            $table->dateTime('photos_changed_at')->nullable()->index();
            $table->json('last_boxes')->nullable();
            $table->json('history')->nullable();               // every "no avisar" on and off: when and who
            $table->timestamps();
        });

        // The customer was told about this box. It follows the box, like the photos.
        Schema::create('order_box_photo_updates', function (Blueprint $table) use ($box) {
            $table->id();
            $box($table);
            $table->unsignedBigInteger('photo_id')->nullable();
            $table->string('channel', 30)->nullable();
            $table->string('message_id')->nullable()->index();
            $table->dateTime('sent_at');
            $table->timestamps();
        });

        // "Revisar: puede que no se pueda enviar". Never deleted.
        Schema::create('order_box_holds', function (Blueprint $table) use ($box) {
            $table->id();
            $box($table);
            $table->string('client_id', 100)->nullable()->unique();
            $table->string('reason', 20);
            $table->string('note', 1000)->nullable();
            $table->json('photo_ids');
            $table->unsignedBigInteger('from_hold_id')->nullable(); // one of that hold's photos was moved here and the others stayed
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->string('resolved_by_name')->nullable();
            $table->string('resolution', 20)->nullable();      // enviar | devolver | retirado | otro
            $table->string('resolution_note', 1000)->nullable();
            $table->string('email_status', 10)->default('pending')->index(); // pending | sending | sent | failed (tried again)
            $table->unsignedSmallInteger('email_attempts')->default(0);
            $table->dateTime('email_claimed_at')->nullable();
            $table->dateTime('email_sent_at')->nullable();
            $table->timestamps();
        });

        // Which order a merged (deleted) one became: a photo still waiting on a phone for the old order finds the one that survived.
        Schema::create('order_merges', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->primary();
            $table->string('order_number')->nullable()->index();
            $table->unsignedBigInteger('into_order_id')->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['order_merges', 'order_box_holds', 'order_box_photo_updates', 'order_box_photo_settings', 'order_box_photos'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
