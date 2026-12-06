<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tracking_code')->unique();
            $table->string('company_id')->index();
            $table->string('sender_name');
            $table->string('sender_phone');
            $table->string('recipient_name');
            $table->string('recipient_phone');
            $table->json('pickup');
            $table->json('dropoff');
            $table->text('package_description')->nullable();
            $table->decimal('weight_kg', 8, 2)->default(0);
            $table->decimal('distance_km', 8, 2)->default(0);
            $table->decimal('fee_amount', 12, 2)->default(0);
            $table->string('currency')->default('ETB');
            $table->string('courier_id')->nullable();
            $table->string('courier_name')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliveries');
    }
};
