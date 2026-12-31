<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** They asked for no more campaign mail (the link in every campaign). Mail about their orders is not marketing. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'marketing_opt_out_at')) Schema::table('users', fn (Blueprint $t) => $t->timestamp('marketing_opt_out_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('marketing_opt_out_at'));
    }
};
