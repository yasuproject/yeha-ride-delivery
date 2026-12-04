<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RideSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockRides') as $ride) {
            DB::table('rides')->updateOrInsert(
                ['id' => $ride['id']],
                [
                    'reference' => $ride['reference'],
                    'company_id' => $ride['companyId'],
                    'passenger_id' => $ride['passengerId'] ?? null,
                    'passenger_name' => $ride['passengerName'],
                    'passenger_phone' => $ride['passengerPhone'],
                    'driver_id' => $ride['driverId'] ?? null,
                    'driver_name' => $ride['driverName'] ?? null,
                    'driver_phone' => $ride['driverPhone'] ?? null,
                    'driver_plate' => $ride['driverPlate'] ?? null,
                    'pickup' => MockData::json($ride['pickup']),
                    'destination' => MockData::json($ride['destination']),
                    'distance_km' => $ride['distanceKm'],
                    'duration_min' => $ride['durationMin'],
                    'fare_amount' => $ride['fareAmount'],
                    'commission_amount' => $ride['commissionAmount'],
                    'driver_earnings' => $ride['driverEarnings'],
                    'currency' => $ride['currency'],
                    'payment_method' => $ride['paymentMethod'],
                    'payment_status' => $ride['paymentStatus'],
                    'status' => $ride['status'],
                    'source' => $ride['source'],
                    'scheduled_for' => MockData::ts($ride['scheduledFor'] ?? null),
                    'timeline' => MockData::json($ride['timeline'] ?? []),
                    'created_at' => MockData::ts($ride['createdAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
