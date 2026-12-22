<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Schema::disableForeignKeyConstraints();

        foreach ([
            'personal_access_tokens',
            'trip_route_points',
            'sos_alerts',
            'driver_notifications',
            'driver_documents',
            'driver_vehicles',
            'driver_settings',
            'driver_availability',
            'support_tickets',
            'ticket_notes',
            'notification_campaigns',
            'notification_templates',
            'notifications',
            'audit_logs',
            'transactions',
            'payout_requests',
            'wallet_recharges',
            'wallet_transactions',
            'wallet_banks',
            'deliveries',
            'rides',
            'dispatch_offers',
            'passengers',
            'drivers',
            'places',
            'users',
            'roles',
            'companies',
        ] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }

        Schema::enableForeignKeyConstraints();

        $this->call([
            CompanySeeder::class,
            RoleSeeder::class,
            UserSeeder::class,
            PlaceSeeder::class,
        ]);
    }
}
