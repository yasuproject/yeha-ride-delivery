<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PassengerSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockPassengers') as $passenger) {
            DB::table('passengers')->updateOrInsert(
                ['id' => $passenger['id']],
                [
                    'company_id' => $passenger['companyId'],
                    'name' => $passenger['name'],
                    'phone' => $passenger['phone'],
                    'email' => $passenger['email'] ?? null,
                    'status' => $passenger['status'],
                    'total_rides' => $passenger['totalRides'],
                    'wallet_balance' => $passenger['walletBalance'],
                    'rating' => $passenger['rating'],
                    'complaints_count' => $passenger['complaintsCount'],
                    'notes' => $passenger['notes'] ?? '',
                    'created_at' => MockData::ts($passenger['createdAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
