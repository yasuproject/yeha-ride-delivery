<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('dispatch_offers')) return;
        Schema::create('dispatch_offers', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('ride_id', 64)->index();
            $table->string('driver_id', 64)->index();
            $table->string('company_id', 64)->nullable()->index();
            $table->string('status', 30)->default('pending')->index(); // pending|accepted|rejected|expired|cancelled
            $table->unsignedInteger('attempt')->default(1);
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('responded_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['ride_id', 'driver_id', 'attempt'], 'dispatch_offer_unique_attempt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_offers');
    }
};
