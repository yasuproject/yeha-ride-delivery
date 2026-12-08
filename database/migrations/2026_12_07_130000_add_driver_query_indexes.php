<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hot-path indexes for the driver app.
 *
 * Every login checks `drivers.phone`, and the dashboard/trip queries filter by
 * driver + status. Without these indexes the driver table scan grows linearly
 * with the fleet, which is the first thing that hurts on shared hosting.
 *
 * Fully reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->index('phone', 'drivers_phone_index');
            $table->index(['company_id', 'availability'], 'drivers_company_availability_index');
        });

        Schema::table('rides', function (Blueprint $table) {
            $table->index(['driver_id', 'status'], 'rides_driver_status_index');
            $table->index(['company_id', 'created_at'], 'rides_company_created_index');
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->index(['courier_id', 'status'], 'deliveries_courier_status_index');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->index(['company_id', 'created_at'], 'transactions_company_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->dropIndex('drivers_phone_index');
            $table->dropIndex('drivers_company_availability_index');
        });

        Schema::table('rides', function (Blueprint $table) {
            $table->dropIndex('rides_driver_status_index');
            $table->dropIndex('rides_company_created_index');
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropIndex('deliveries_courier_status_index');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex('transactions_company_created_index');
        });
    }
};
