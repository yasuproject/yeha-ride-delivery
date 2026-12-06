<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('slug')->unique();
            $table->string('status')->default('pending');
            $table->string('subscription_plan')->default('starter');
            $table->string('subscription_expires_at')->nullable();
            $table->json('branding');
            $table->json('modules');
            $table->json('fare_config');
            $table->json('stats');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
