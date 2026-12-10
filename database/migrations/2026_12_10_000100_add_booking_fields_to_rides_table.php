<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            // Client-generated idempotency key. A retried request returns the
            // already-created ride instead of booking the passenger twice.
            $table->string('client_request_id')->nullable()->unique()->after('reference');
            $table->string('fare_category')->nullable()->after('duration_min');
            $table->json('fare_breakdown')->nullable()->after('fare_category');
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropUnique(['client_request_id']);
            $table->dropColumn(['client_request_id', 'fare_category', 'fare_breakdown']);
        });
    }
};
