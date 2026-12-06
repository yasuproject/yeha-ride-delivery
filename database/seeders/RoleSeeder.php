<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockRoles') as $role) {
            DB::table('roles')->updateOrInsert(
                ['key' => $role['key']],
                [
                    'name' => $role['name'],
                    'description' => $role['description'] ?? null,
                    'is_system' => $role['isSystem'] ?? true,
                    'default_route' => $role['defaultRoute'] ?? '/',
                    'permissions' => MockData::json($role['permissions']),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
