<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('drivers')) {
            Schema::table('drivers', function (Blueprint $table) {
                try { $table->index(['company_id', 'availability'], 'drivers_company_availability_idx'); } catch (\Throwable $e) {}
                try { $table->index(['availability', 'last_location_at'], 'drivers_availability_lastloc_idx'); } catch (\Throwable $e) {}
                try { $table->index(['active_trip_id'], 'drivers_active_trip_idx'); } catch (\Throwable $e) {}
                try { $table->index(['last_heartbeat_at'], 'drivers_last_heartbeat_idx'); } catch (\Throwable $e) {}
            });
        }

        if (Schema::hasTable('rides')) {
            Schema::table('rides', function (Blueprint $table) {
                try { $table->index(['company_id', 'status', 'created_at'], 'rides_company_status_created_idx'); } catch (\Throwable $e) {}
                try { $table->index(['driver_id', 'status'], 'rides_driver_status_idx'); } catch (\Throwable $e) {}
                try { $table->index(['status', 'created_at'], 'rides_status_created_idx'); } catch (\Throwable $e) {}
            });
        }

        if (Schema::hasTable('dispatch_offers')) {
            Schema::table('dispatch_offers', function (Blueprint $table) {
                try { $table->index(['ride_id', 'status'], 'dispatch_offers_ride_status_idx'); } catch (\Throwable $e) {}
                try { $table->index(['driver_id', 'status'], 'dispatch_offers_driver_status_idx'); } catch (\Throwable $e) {}
                try { $table->index(['status', 'expires_at'], 'dispatch_offers_status_expires_idx'); } catch (\Throwable $e) {}
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('drivers')) {
            Schema::table('drivers', function (Blueprint $table) {
                try { $table->dropIndex('drivers_company_availability_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('drivers_availability_lastloc_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('drivers_active_trip_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('drivers_last_heartbeat_idx'); } catch (\Throwable $e) {}
            });
        }
        if (Schema::hasTable('rides')) {
            Schema::table('rides', function (Blueprint $table) {
                try { $table->dropIndex('rides_company_status_created_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('rides_driver_status_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('rides_status_created_idx'); } catch (\Throwable $e) {}
            });
        }
        if (Schema::hasTable('dispatch_offers')) {
            Schema::table('dispatch_offers', function (Blueprint $table) {
                try { $table->dropIndex('dispatch_offers_ride_status_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('dispatch_offers_driver_status_idx'); } catch (\Throwable $e) {}
                try { $table->dropIndex('dispatch_offers_status_expires_idx'); } catch (\Throwable $e) {}
            });
        }
    }
};
