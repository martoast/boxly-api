<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PO BOX CHECK (Alex, 2026-12-28): one row per package the PO box says it received for us. A message naming 3 numbers is 3 rows
 * (external_id "<message id>#1", "#2", "#3"). A notice may have no tracking number (Suite stored the first ones blank): the raw
 * text is kept, and a later read of the same message fills the row in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_notices', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20); // whatsapp | import | manual
            $table->string('external_id', 191);
            $table->dateTime('received_at')->index(); // UTC
            $table->string('tracking_number', 100)->nullable()->index(); // normalised, see MailboxNoticeText::key
            $table->string('carrier', 40)->nullable();
            $table->text('text')->nullable();
            $table->boolean('text_from_export')->default(false); // paired by its time, so Suite's own words may still move it to a neighbour
            $table->text('media_url')->nullable();
            $table->string('raw_type', 40)->nullable();
            $table->unique(['source', 'external_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_notices');
    }
};
