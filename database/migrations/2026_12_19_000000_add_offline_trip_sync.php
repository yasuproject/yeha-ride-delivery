<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            if (! Schema::hasColumn('rides', 'client_trip_uuid')) {
                // Client generated trip UUID. Unique so an offline trip can
                // never create a second ride on the server.
                $table->string('client_trip_uuid', 80)->nullable()->unique()->after('client_request_id');
            }
            if (! Schema::hasColumn('rides', 'synced_offline_at')) {
                $table->timestamp('synced_offline_at')->nullable()->after('completed_at');
            }
        });

        if (! Schema::hasTable('ride_sync_keys')) {
            Schema::create('ride_sync_keys', function (Blueprint $table) {
                // One row per completed request. Replaying the same key returns
                // the stored completed trip instead of completing it again.
                $table->string('idempotency_key', 100)->primary();
                $table->string('ride_id', 60)->index();
                $table->string('endpoint', 40)->default('complete');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_sync_keys');

        Schema::table('rides', function (Blueprint $table) {
            if (Schema::hasColumn('rides', 'client_trip_uuid')) {
                $table->dropUnique(['client_trip_uuid']);
                $table->dropColumn('client_trip_uuid');
            }
            if (Schema::hasColumn('rides', 'synced_offline_at')) {
                $table->dropColumn('synced_offline_at');
            }
        });
    }
};
