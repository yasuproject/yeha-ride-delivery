<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_notifications', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('title');
            $table->text('body');
            $table->string('category')->default('system');
            $table->string('type')->default('info');
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        Schema::create('driver_documents', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('doc_type');
            $table->string('status')->default('pending');
            $table->string('file_url')->nullable();
            $table->string('file_name')->nullable();
            $table->date('expiry_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['driver_id', 'doc_type']);
        });

        Schema::create('driver_vehicles', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('type')->default('sedan');
            $table->string('make')->nullable();
            $table->string('model');
            $table->string('year')->nullable();
            $table->string('color')->nullable();
            $table->string('plate_number');
            $table->unsignedInteger('seats')->default(4);
            $table->string('category')->default('Ride');
            $table->string('status')->default('active');
            $table->boolean('is_active')->default(false);
            $table->date('insurance_expiry')->nullable();
            $table->timestamps();
        });

        Schema::create('driver_support_tickets', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('ticket_number')->unique();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('subject');
            $table->string('category')->default('general');
            $table->string('priority')->default('normal');
            $table->string('status')->default('open');
            $table->timestamps();
        });

        Schema::create('driver_support_messages', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('ticket_id')->index();
            $table->string('sender_type');
            $table->string('sender_name')->nullable();
            $table->text('message');
            $table->timestamps();
        });

        Schema::create('driver_settings', function (Blueprint $table) {
            $table->string('driver_id')->primary();
            $table->boolean('online')->default(false);
            $table->boolean('notifications_enabled')->default(true);
            $table->boolean('trip_alerts')->default(true);
            $table->boolean('promo_alerts')->default(true);
            $table->boolean('sound_enabled')->default(true);
            $table->boolean('vibration_enabled')->default(true);
            $table->string('preferred_language')->default('en');
            $table->string('theme_mode')->default('light');
            $table->json('preferences')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_settings');
        Schema::dropIfExists('driver_support_messages');
        Schema::dropIfExists('driver_support_tickets');
        Schema::dropIfExists('driver_vehicles');
        Schema::dropIfExists('driver_documents');
        Schema::dropIfExists('driver_notifications');
    }
};