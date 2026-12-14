<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'connection_status')) {
                $table->string('connection_status', 30)->default('disconnected')->after('availability');
            }
            if (!Schema::hasColumn('drivers', 'last_heartbeat_at')) {
                $table->timestamp('last_heartbeat_at')->nullable()->after('last_location_at');
            }
            if (!Schema::hasColumn('drivers', 'last_seen_at')) {
                $table->timestamp('last_seen_at')->nullable()->after('last_heartbeat_at');
            }
            if (!Schema::hasColumn('drivers', 'active_trip_id')) {
                $table->string('active_trip_id', 64)->nullable()->after('last_seen_at');
            }
            if (!Schema::hasColumn('drivers', 'offline_reason')) {
                $table->string('offline_reason', 60)->nullable()->after('active_trip_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            foreach (['offline_reason','active_trip_id','last_seen_at','last_heartbeat_at','connection_status'] as $col) {
                if (Schema::hasColumn('drivers', $col)) $table->dropColumn($col);
            }
        });
    }
};
