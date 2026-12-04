<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AuditLogSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockAuditLogs') as $log) {
            DB::table('audit_logs')->updateOrInsert(
                ['id' => $log['id']],
                [
                    'company_id' => $log['companyId'] ?? null,
                    'actor_name' => $log['actorName'],
                    'actor_role' => $log['actorRole'],
                    'action' => $log['action'],
                    'resource' => $log['resource'],
                    'details' => $log['details'] ?? null,
                    'ip_address' => $log['ipAddress'] ?? null,
                    'created_at' => MockData::ts($log['createdAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
