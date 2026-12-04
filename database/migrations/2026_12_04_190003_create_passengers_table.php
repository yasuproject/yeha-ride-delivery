<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passengers', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('company_id')->index();
            $table->string('name');
            $table->string('phone')->index();
            $table->string('email')->nullable();
            $table->string('status')->default('active');
            $table->unsignedInteger('total_rides')->default(0);
            $table->decimal('wallet_balance', 12, 2)->default(0);
            $table->decimal('rating', 3, 2)->default(5);
            $table->unsignedInteger('complaints_count')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passengers');
    }
};
