<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $adminPassword = (string) env('ADMIN_SEED_PASSWORD', 'password');

        foreach (MockData::get('mockUsers') as $user) {
            $role = $user['role'] ?? '';
            if (!in_array($role, ['super_admin', 'company_admin'], true)) {
                continue;
            }

            DB::table('users')->updateOrInsert(
                ['id' => $user['id']],
                [
                    'company_id' => $user['companyId'],
                    'name' => $user['name'],
                    'email' => $user['email'],
                    'phone' => $user['phone'] ?? null,
                    'role' => $role,
                    'avatar_url' => $user['avatarUrl'] ?? null,
                    'status' => $user['status'] ?? 'active',
                    'last_login_at' => MockData::ts($user['lastLoginAt'] ?? null),
                    'email_verified_at' => now(),
                    'password' => Hash::make($adminPassword),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
