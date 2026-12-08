<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per box-prep billing request (POST /admin/box-prep/bill): the same idempotency key returns the same result. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('box_prep_bills', function (Blueprint $t) {
            $t->id();
            $t->string('idempotency_key', 120)->unique();
            $t->foreignId('customer_id');
            $t->foreignId('order_id')->nullable();
            $t->json('response');
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('box_prep_bills');
    }
};
