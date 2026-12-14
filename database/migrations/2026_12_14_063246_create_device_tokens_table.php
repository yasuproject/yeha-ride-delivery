<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type', 30); // driver | admin
            $table->string('owner_id', 100);
            $table->string('platform', 30)->nullable(); // android | ios | web
            $table->string('token', 255);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['owner_type', 'owner_id']);
            $table->unique('token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
