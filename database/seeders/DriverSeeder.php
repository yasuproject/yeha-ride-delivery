<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DriverSeeder extends Seeder
{
    private function generatePublicDriverId(): string
    {
        return 'YA-' . str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    }

    public function run(): void
    {
        foreach (MockData::get('mockDrivers') as $driver) {
            $existing = DB::table('drivers')->where('id', $driver['id'])->value('public_driver_id');
            $publicId = $existing ?: $this->generatePublicDriverId();
            DB::table('drivers')->updateOrInsert(
                ['id' => $driver['id']],
                [
                    'public_driver_id' => $publicId,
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

        $mekelleDrivers = [
            ['id' => 'drv_mk_001', 'first_name' => 'Samuel', 'last_name' => 'Gebre', 'phone' => '+251914100001', 'email' => 'samuel.gebre@yeharide.et', 'model' => 'Toyota Corolla 2020', 'color' => 'White', 'plate' => 'TG-3-A10001', 'license' => 'TG-DL-10001', 'types' => ['ride'], 'availability' => 'online', 'status' => 'approved', 'lat' => 13.4967, 'lng' => 39.4753, 'address' => 'Romanat Square, Mekelle'],
            ['id' => 'drv_mk_002', 'first_name' => 'Mebrahtu', 'last_name' => 'Haile', 'phone' => '+251914100002', 'email' => 'mebrahtu.haile@yeharide.et', 'model' => 'Hyundai Accent 2019', 'color' => 'Silver', 'plate' => 'TG-3-A10002', 'license' => 'TG-DL-10002', 'types' => ['delivery'], 'availability' => 'online', 'status' => 'approved', 'lat' => 13.4979, 'lng' => 39.4614, 'address' => 'Hawelti, Mekelle'],
            ['id' => 'drv_mk_003', 'first_name' => 'Rahel', 'last_name' => 'Tesfay', 'phone' => '+251914100003', 'email' => 'rahel.tesfay@yeharide.et', 'model' => 'Suzuki Dzire 2021', 'color' => 'Blue', 'plate' => 'TG-3-A10003', 'license' => 'TG-DL-10003', 'types' => ['carwash'], 'availability' => 'offline', 'status' => 'approved', 'lat' => 13.4793, 'lng' => 39.4856, 'address' => 'Mekelle University, Endayesus'],
            ['id' => 'drv_mk_004', 'first_name' => 'Yonas', 'last_name' => 'Berhe', 'phone' => '+251914100004', 'email' => 'yonas.berhe@yeharide.et', 'model' => 'Toyota Vitz 2018', 'color' => 'Black', 'plate' => 'TG-3-A10004', 'license' => 'TG-DL-10004', 'types' => ['ride', 'delivery'], 'availability' => 'online', 'status' => 'approved', 'lat' => 13.4858, 'lng' => 39.4602, 'address' => 'Adi Haki, Mekelle'],
            ['id' => 'drv_mk_005', 'first_name' => 'Haben', 'last_name' => 'Kidane', 'phone' => '+251914100005', 'email' => 'haben.kidane@yeharide.et', 'model' => 'Kia Picanto 2022', 'color' => 'Red', 'plate' => 'TG-3-A10005', 'license' => 'TG-DL-10005', 'types' => ['ride', 'carwash'], 'availability' => 'busy', 'status' => 'approved', 'lat' => 13.5112, 'lng' => 39.4618, 'address' => 'Ayder, Mekelle'],
            ['id' => 'drv_mk_006', 'first_name' => 'Luwam', 'last_name' => 'Girmay', 'phone' => '+251714100006', 'email' => 'luwam.girmay@yeharide.et', 'model' => 'Toyota Yaris 2020', 'color' => 'Gray', 'plate' => 'TG-3-A10006', 'license' => 'TG-DL-10006', 'types' => ['delivery', 'carwash'], 'availability' => 'online', 'status' => 'approved', 'lat' => 13.4578, 'lng' => 39.5469, 'address' => 'Quiha, Mekelle'],
            ['id' => 'drv_mk_007', 'first_name' => 'Teklay', 'last_name' => 'Meles', 'phone' => '+251914100007', 'email' => 'teklay.meles@yeharide.et', 'model' => 'Nissan Sunny 2017', 'color' => 'White', 'plate' => 'TG-3-A10007', 'license' => 'TG-DL-10007', 'types' => ['ride', 'delivery', 'carwash'], 'availability' => 'online', 'status' => 'approved', 'lat' => 13.5236, 'lng' => 39.4722, 'address' => 'Lachi, Mekelle'],
            ['id' => 'drv_mk_008', 'first_name' => 'Selam', 'last_name' => 'Tadesse', 'phone' => '+251914100008', 'email' => 'selam.tadesse@yeharide.et', 'model' => 'Toyota Corolla 2019', 'color' => 'Silver', 'plate' => 'TG-3-A10008', 'license' => 'TG-DL-10008', 'types' => ['ride'], 'availability' => 'offline', 'status' => 'pending', 'lat' => 13.5081, 'lng' => 39.4834, 'address' => 'Semen, Mekelle'],
            ['id' => 'drv_mk_009', 'first_name' => 'Kiros', 'last_name' => 'Alem', 'phone' => '+251714100009', 'email' => 'kiros.alem@yeharide.et', 'model' => 'Hyundai Tucson 2021', 'color' => 'Black', 'plate' => 'TG-3-A10009', 'license' => 'TG-DL-10009', 'types' => ['delivery'], 'availability' => 'busy', 'status' => 'approved', 'lat' => 13.4892, 'lng' => 39.4741, 'address' => 'Hadnet, Mekelle'],
            ['id' => 'drv_mk_010', 'first_name' => 'Genet', 'last_name' => 'Wolde', 'phone' => '+251914100010', 'email' => 'genet.wolde@yeharide.et', 'model' => 'Suzuki Swift 2023', 'color' => 'Blue', 'plate' => 'TG-3-A10010', 'license' => 'TG-DL-10010', 'types' => ['ride', 'delivery'], 'availability' => 'online', 'status' => 'approved', 'lat' => 13.4910, 'lng' => 39.4770, 'address' => 'Kedamay Weyane, Mekelle'],
        ];

        foreach ($mekelleDrivers as $i => $d) {
            $existing = DB::table('drivers')->where('id', $d['id'])->value('public_driver_id');
            $publicId = $existing ?: $this->generatePublicDriverId();
            DB::table('drivers')->updateOrInsert(
                ['id' => $d['id']],
                [
                    'public_driver_id' => $publicId,
                    'company_id' => 'comp_yeha',
                    'first_name' => $d['first_name'],
                    'last_name' => $d['last_name'],
                    'name' => $d['first_name'] . ' ' . $d['last_name'],
                    'phone' => $d['phone'],
                    'email' => $d['email'],
                    'avatar_url' => null,
                    'vehicle_model' => $d['model'],
                    'vehicle_color' => $d['color'],
                    'plate_number' => $d['plate'],
                    'driving_license_number' => $d['license'],
                    'vehicle_type' => 'sedan',
                    'service_types' => json_encode($d['types']),
                    'availability' => $d['availability'],
                    'verification_status' => $d['status'],
                    'location' => json_encode(['lat' => $d['lat'], 'lng' => $d['lng'], 'address' => $d['address']]),
                    'last_location_at' => now()->subMinutes($i * 7),
                    'rating' => round(4.3 + (($i % 7) * 0.1), 2),
                    'total_rides' => 20 + ($i * 11),
                    'earnings_today' => 300 + ($i * 75),
                    'wallet_balance' => 1000 + ($i * 250),
                    'complaints_count' => $i % 3,
                    'joined_at' => now()->subDays(30 - $i)->toDateString(),
                    'documents' => json_encode([['id' => 'doc_' . $d['id'], 'type' => 'driving_license', 'documentNumber' => $d['license'], 'expiresAt' => '2029-12-31', 'status' => 'approved']]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
