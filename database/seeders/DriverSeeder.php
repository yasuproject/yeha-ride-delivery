<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DriverSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockDrivers') as $driver) {
            DB::table('drivers')->updateOrInsert(
                ['id' => $driver['id']],
                [
                    'company_id' => $driver['companyId'],
                    'name' => $driver['name'],
                    'phone' => $driver['phone'],
                    'email' => $driver['email'] ?? null,
                    'avatar_url' => $driver['avatarUrl'] ?? null,
                    'vehicle_model' => $driver['vehicleModel'],
                    'vehicle_color' => $driver['vehicleColor'],
                    'plate_number' => $driver['plateNumber'],
                    'vehicle_type' => $driver['vehicleType'],
                    'availability' => $driver['availability'],
                    'verification_status' => $driver['verificationStatus'],
                    'location' => MockData::json($driver['location']),
                    'last_location_at' => MockData::ts($driver['lastLocationAt'] ?? null),
                    'rating' => $driver['rating'],
                    'total_rides' => $driver['totalRides'],
                    'earnings_today' => $driver['earningsToday'],
                    'wallet_balance' => $driver['walletBalance'],
                    'complaints_count' => $driver['complaintsCount'],
                    'joined_at' => $driver['joinedAt'] ?? null,
                    'documents' => MockData::json($driver['documents'] ?? []),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
