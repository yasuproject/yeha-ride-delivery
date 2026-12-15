<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dispatch_offers', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('ride_id', 64)->index();
            $table->string('driver_id', 64)->index();
            $table->string('company_id', 64)->nullable()->index();
            $table->string('status', 30)->default('pending')->index();
            $table->unsignedInteger('attempt')->default(1);
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('responded_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['ride_id', 'driver_id', 'attempt'], 'dispatch_offers_unique_attempt');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dispatch_offers');
    }
};
