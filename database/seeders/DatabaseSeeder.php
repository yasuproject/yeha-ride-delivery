<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(WalletBankSeeder::class);
        Schema::disableForeignKeyConstraints();

        foreach ([
            'personal_access_tokens',
            'places',
            'ticket_notes',
            'support_tickets',
            'notification_campaigns',
            'notification_templates',
            'audit_logs',
            'transactions',
            'payout_requests',
            'deliveries',
            'rides',
            'passengers',
            'drivers',
            'users',
            'roles',
            'companies',
        ] as $table) {
            DB::table($table)->truncate();
        }

        Schema::enableForeignKeyConstraints();

        $this->call([
            CompanySeeder::class,
            RoleSeeder::class,
            UserSeeder::class,
            DriverSeeder::class,
            PassengerSeeder::class,
            RideSeeder::class,
            DeliverySeeder::class,
            FinanceSeeder::class,
            SupportSeeder::class,
            NotificationSeeder::class,
            AuditLogSeeder::class,
            PlaceSeeder::class,
        ]);
    }
}
