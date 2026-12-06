<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class NotificationSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockNotifications') as $campaign) {
            DB::table('notification_campaigns')->updateOrInsert(
                ['id' => $campaign['id']],
                [
                    'company_id' => $campaign['companyId'],
                    'title' => $campaign['title'],
                    'message' => $campaign['message'],
                    'audience' => $campaign['audience'],
                    'channel' => $campaign['channel'],
                    'recipient_count' => $campaign['recipientCount'] ?? 0,
                    'status' => $campaign['status'],
                    'sent_at' => MockData::ts($campaign['sentAt'] ?? null),
                    'created_at' => MockData::ts($campaign['sentAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }

        foreach (MockData::get('mockNotificationTemplates') as $template) {
            DB::table('notification_templates')->updateOrInsert(
                ['id' => $template['id']],
                [
                    'name' => $template['name'],
                    'channel' => $template['channel'],
                    'subject' => $template['subject'] ?? null,
                    'body' => $template['body'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
