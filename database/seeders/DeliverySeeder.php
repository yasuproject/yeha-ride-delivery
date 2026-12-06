<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DeliverySeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockDeliveries') as $delivery) {
            DB::table('deliveries')->updateOrInsert(
                ['id' => $delivery['id']],
                [
                    'tracking_code' => $delivery['trackingCode'],
                    'company_id' => $delivery['companyId'],
                    'sender_name' => $delivery['senderName'],
                    'sender_phone' => $delivery['senderPhone'],
                    'recipient_name' => $delivery['recipientName'],
                    'recipient_phone' => $delivery['recipientPhone'],
                    'pickup' => MockData::json($delivery['pickup']),
                    'dropoff' => MockData::json($delivery['dropoff']),
                    'package_description' => $delivery['packageDescription'] ?? '',
                    'weight_kg' => $delivery['weightKg'] ?? 0,
                    'distance_km' => $delivery['distanceKm'] ?? 0,
                    'fee_amount' => $delivery['feeAmount'] ?? 0,
                    'currency' => $delivery['currency'] ?? 'ETB',
                    'courier_id' => $delivery['courierId'] ?? null,
                    'courier_name' => $delivery['courierName'] ?? null,
                    'status' => $delivery['status'],
                    'created_at' => MockData::ts($delivery['createdAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
