<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CompanySeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockCompanies') as $company) {
            DB::table('companies')->updateOrInsert(
                ['id' => $company['id']],
                [
                    'slug' => $company['slug'],
                    'status' => $company['status'],
                    'subscription_plan' => $company['subscriptionPlan'],
                    'subscription_expires_at' => $company['subscriptionExpiresAt'] ?? null,
                    'branding' => MockData::json($company['branding']),
                    'modules' => MockData::json($company['modules']),
                    'fare_config' => MockData::json($company['fareConfig']),
                    'stats' => MockData::json($company['stats']),
                    'created_at' => MockData::ts($company['createdAt']) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
