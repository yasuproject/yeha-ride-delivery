<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rides', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('reference')->unique();
            $table->string('company_id')->index();
            $table->string('passenger_id')->nullable();
            $table->string('passenger_name');
            $table->string('passenger_phone');
            $table->string('driver_id')->nullable();
            $table->string('driver_name')->nullable();
            $table->string('driver_phone')->nullable();
            $table->string('driver_plate')->nullable();
            $table->json('pickup');
            $table->json('destination');
            $table->decimal('distance_km', 8, 2)->default(0);
            $table->unsignedInteger('duration_min')->default(0);
            $table->decimal('fare_amount', 12, 2)->default(0);
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->decimal('driver_earnings', 12, 2)->default(0);
            $table->string('currency')->default('ETB');
            $table->string('payment_method')->default('cash');
            $table->string('payment_status')->default('pending');
            $table->string('status')->default('pending');
            $table->string('source')->default('dispatcher');
            $table->timestamp('scheduled_for')->nullable();
            $table->json('timeline');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rides');
    }
};
