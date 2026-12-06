<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drivers', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('company_id')->index();
            $table->string('name');
            $table->string('phone');
            $table->string('email')->nullable();
            $table->string('avatar_url')->nullable();
            $table->string('vehicle_model');
            $table->string('vehicle_color');
            $table->string('plate_number');
            $table->string('vehicle_type')->default('sedan');
            $table->string('availability')->default('offline');
            $table->string('verification_status')->default('pending');
            $table->json('location')->nullable();
            $table->timestamp('last_location_at')->nullable();
            $table->decimal('rating', 3, 2)->default(5);
            $table->unsignedInteger('total_rides')->default(0);
            $table->decimal('earnings_today', 12, 2)->default(0);
            $table->decimal('wallet_balance', 12, 2)->default(0);
            $table->unsignedInteger('complaints_count')->default(0);
            $table->string('joined_at')->nullable();
            $table->json('documents')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drivers');
    }
};
