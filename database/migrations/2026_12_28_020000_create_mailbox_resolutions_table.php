<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PO BOX CHECK (2026-12-28): a person settled a difference. On a notice OR on a scan, exactly one (the controller enforces it),
 * and one per row: settling it again replaces the reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->nullable()->unique()->constrained('mailbox_notices')->cascadeOnDelete();
            $table->foreignId('label_scan_id')->nullable()->unique()->constrained('label_scans')->cascadeOnDelete();
            $table->string('reason', 20); // found | not_ours | returned | with_po_box | lost | duplicate | other
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_resolutions');
    }
};
