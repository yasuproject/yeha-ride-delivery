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
            $table->string('owner_type'); // driver | admin
            $table->string('owner_id');
            $table->string('platform')->nullable(); // android | ios | web
            $table->text('token');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index(['owner_type', 'owner_id']);
            $table->unique(['owner_type', 'owner_id', 'token'], 'device_tokens_owner_token_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
