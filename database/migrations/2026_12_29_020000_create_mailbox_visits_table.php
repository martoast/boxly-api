<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PO BOX PICKUP, STEP BY STEP (Alex, 2026-12-29): one row per time somebody goes for the packages with the guided flow: how many we
 * expected, how many he was given, what the clerk said, how it ended. Its scans carry visit_id. label_scans.visit_id is the LAST step
 * here on purpose: the code takes it as "the migration is done".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mailbox_visits')) {
            Schema::create('mailbox_visits', function (Blueprint $table) {
                $table->id();
                $table->string('location', 20)->default('san_diego');
                $table->dateTime('started_at')->index(); // UTC, like every other time here
                $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
                $table->json('people'); // user ids doing it: who started it and who joined
                $table->unsignedInteger('expected')->nullable(); // announced when it started; null: the notices had stopped
                $table->unsignedInteger('counted')->nullable();  // what he ended up with: how many there are to scan
                $table->string('clerk_answer', 20)->nullable();  // all | rest_given | not_there
                $table->dateTime('scanning_at')->nullable();
                $table->dateTime('finished_at')->nullable()->index();
                $table->string('result', 10)->nullable();        // complete | left
                $table->unsignedInteger('left_count')->nullable(); // counted and never scanned; null: he never said how many he had
                $table->foreignId('pickup_id')->nullable()->constrained('mailbox_pickups')->nullOnDelete(); // its receipt
                $table->timestamps();
            });
        }
        Schema::table('label_scans', function (Blueprint $table) {
            // the phone's own id of an upload: sending it again (no signal, no answer) never makes a second package
            if (! Schema::hasColumn('label_scans', 'scan_key')) $table->string('scan_key', 70)->nullable()->unique();
        });
        Schema::table('label_scans', function (Blueprint $table) {
            if (! Schema::hasColumn('label_scans', 'visit_id')) $table->foreignId('visit_id')->nullable()->constrained('mailbox_visits')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('label_scans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('visit_id');
            $table->dropUnique(['scan_key']);
            $table->dropColumn('scan_key');
        });
        Schema::dropIfExists('mailbox_visits');
    }
};
