<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A chat the customer deletes (or the 10-chat limit drops) leaves THEIR list but stays for the admin's chat review (Alex 2026-12-14:
 * "removed from the user's page but we still need the record of it in the admin"). deleted_reason: customer | limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->softDeletes();
            $table->string('deleted_reason', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn('deleted_reason');
        });
    }
};
