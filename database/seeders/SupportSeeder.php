<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SupportSeeder extends Seeder
{
    public function run(): void
    {
        foreach (MockData::get('mockSupportTickets') as $ticket) {
            $createdAt = MockData::ts($ticket['createdAt'] ?? null) ?? now();

            DB::table('support_tickets')->updateOrInsert(
                ['id' => $ticket['id']],
                [
                    'ticket_number' => $ticket['ticketNumber'],
                    'company_id' => $ticket['companyId'],
                    'subject' => $ticket['subject'],
                    'category' => $ticket['category'],
                    'reporter_type' => $ticket['reporterType'],
                    'reporter_name' => $ticket['reporterName'],
                    'reporter_phone' => $ticket['reporterPhone'],
                    'assigned_to' => $ticket['assignedTo'] ?? null,
                    'priority' => $ticket['priority'],
                    'status' => $ticket['status'],
                    'ride_reference' => $ticket['rideReference'] ?? null,
                    'created_at' => $createdAt,
                    'updated_at' => now(),
                ]
            );

            foreach ($ticket['notes'] ?? [] as $note) {
                DB::table('ticket_notes')->updateOrInsert(
                    ['id' => $note['id']],
                    [
                        'support_ticket_id' => $ticket['id'],
                        'author_name' => $note['authorName'],
                        'author_role' => $note['authorRole'],
                        'content' => $note['content'],
                        'is_internal' => $note['isInternal'] ?? false,
                        'created_at' => MockData::ts($note['createdAt'] ?? null) ?? now(),
                        'updated_at' => now(),
                    ]
                );
            }
        }
    }
}
