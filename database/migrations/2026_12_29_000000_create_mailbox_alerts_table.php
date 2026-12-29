<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PO BOX CHECK (Alex, 2026-12-28): one row per thing the alert email already told (boxly:mailbox-alerts), so nothing is told twice. The
 * unique event_key is taken before the mail goes out. The row "first_run" is when the alerts began: nothing older is ever sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 100)->unique(); // first_run | pickup:p12 | pickup:s345 | late_receipt:pickup:s345 | notices_silent:<time> | receipts_silent:<time>
            $table->string('kind', 30)->index();
            $table->string('status', 10); // seen (never sent) | sending | sent | failed (tried again on the next run)
            $table->string('subject')->nullable();
            $table->json('refs')->nullable(); // {pickups: [ids], scans: [ids], no_receipt: bool}: what a pickup's mail was about, whatever its key becomes
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_alerts');
    }
};
