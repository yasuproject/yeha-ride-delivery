<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ride_dispatch_offers', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('ride_id')->index();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('status')->default('pending')->index(); // pending, accepted, rejected, cancelled, expired
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['ride_id', 'driver_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_dispatch_offers');
    }
};
