<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One accepted offer per ride enforced by the database, not just by
        // application-level locking (works on both MySQL and SQLite).
        Schema::table('ride_dispatch_offers', function (Blueprint $table) {
            if (! Schema::hasColumn('ride_dispatch_offers', 'accepted_lock')) {
                $table->string('accepted_lock')->nullable()->unique();
            }
            if (! Schema::hasIndex('ride_dispatch_offers', 'ride_dispatch_offers_ride_status_idx')) {
                $table->index(['ride_id', 'status'], 'ride_dispatch_offers_ride_status_idx');
            }
            if (! Schema::hasIndex('ride_dispatch_offers', 'ride_dispatch_offers_driver_status_idx')) {
                $table->index(['driver_id', 'status'], 'ride_dispatch_offers_driver_status_idx');
            }
            if (! Schema::hasIndex('ride_dispatch_offers', 'ride_dispatch_offers_expires_idx')) {
                $table->index('expires_at', 'ride_dispatch_offers_expires_idx');
            }
        });

        // Supports duplicate active passenger phone detection on booking.
        Schema::table('rides', function (Blueprint $table) {
            if (! Schema::hasIndex('rides', 'rides_passenger_phone_status_idx')) {
                $table->index(['passenger_phone', 'status'], 'rides_passenger_phone_status_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            if (Schema::hasIndex('rides', 'rides_passenger_phone_status_idx')) {
                $table->dropIndex('rides_passenger_phone_status_idx');
            }
        });

        Schema::table('ride_dispatch_offers', function (Blueprint $table) {
            foreach ([
                'ride_dispatch_offers_expires_idx',
                'ride_dispatch_offers_driver_status_idx',
                'ride_dispatch_offers_ride_status_idx',
            ] as $index) {
                if (Schema::hasIndex('ride_dispatch_offers', $index)) {
                    $table->dropIndex($index);
                }
            }
            if (Schema::hasColumn('ride_dispatch_offers', 'accepted_lock')) {
                if (Schema::hasIndex('ride_dispatch_offers', 'ride_dispatch_offers_accepted_lock_unique')) {
                    $table->dropUnique('ride_dispatch_offers_accepted_lock_unique');
                }
                $table->dropColumn('accepted_lock');
            }
        });
    }
};
