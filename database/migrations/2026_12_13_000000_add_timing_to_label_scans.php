<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long each scan took ON THE PHONE (2026-12-13: San Diego and Tijuana have a weak connection and say scanning is slow):
 * capture, barcode decode, the label read, the data upload, the photo upload, the photo's bytes — so we can see whether the
 * seconds go to the network or to the phone. Written by the phone; read by us, never shown to customers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('label_scans', function (Blueprint $table) {
            $table->json('timing')->nullable()->after('barcodes');
        });
    }

    public function down(): void
    {
        Schema::table('label_scans', function (Blueprint $table) {
            $table->dropColumn('timing');
        });
    }
};
