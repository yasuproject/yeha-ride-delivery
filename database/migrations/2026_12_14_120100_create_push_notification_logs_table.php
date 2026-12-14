<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('push_notification_logs')) {
            Schema::create('push_notification_logs', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('owner_type', 30)->index();
                $table->string('owner_id', 64)->index();
                $table->string('device_token_id', 64)->nullable()->index();
                $table->string('token_hash', 64)->nullable()->index();
                $table->string('type', 80)->nullable()->index();
                $table->string('title', 190)->nullable();
                $table->text('body')->nullable();
                $table->json('data')->nullable();
                $table->string('status', 30)->default('pending')->index();
                $table->string('provider', 30)->nullable();
                $table->text('error')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('push_notification_logs');
    }
};
