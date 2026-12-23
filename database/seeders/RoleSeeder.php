<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $allowed = ['super_admin', 'company_owner', 'company_admin', 'operations_manager', 'finance_manager', 'accountant', 'customer_support', 'driver_manager', 'auditor', 'call_center'];

        foreach (MockData::get('mockRoles') as $role) {
            $key = $role['key'] ?? '';
            if (!in_array($key, $allowed, true)) {
                continue;
            }

            $permissions = $role['permissions'] ?? [];
            unset($permissions['dispatch'], $permissions['call_center']);

            DB::table('roles')->updateOrInsert(
                ['key' => $key],
                [
                    'name' => $role['name'],
                    'description' => $role['description'] ?? null,
                    'is_system' => $role['isSystem'] ?? true,
                    'default_route' => $role['defaultRoute'] ?? '/',
                    'permissions' => MockData::json($permissions),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
