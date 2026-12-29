<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PO BOX CHECK (2026-12-28): one visit to the PO box, with what its receipt charged (1 USD per package).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_pickups', function (Blueprint $table) {
            $table->id();
            $table->dateTime('picked_up_at')->index(); // UTC
            $table->unsignedInteger('charged_count')->nullable();
            $table->unsignedInteger('charged_amount_cents')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('source', 20)->default('manual'); // manual | receipt
            $table->string('external_id', 191)->nullable()->unique();
            $table->text('note')->nullable();
            // charged and not scanned, and a person knows why: how many packages that covers, and the reason
            $table->unsignedInteger('gap_settled')->nullable();
            $table->text('gap_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_pickups');
    }
};
