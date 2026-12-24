<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::disableForeignKeyConstraints();

        // Remove dispatcher accounts/role. Keep call_center role (no dispatch UI/integration yet).
        if (Schema::hasTable('users')) {
            DB::table('users')->whereIn('role', ['dispatcher'])->delete();
        }

        if (Schema::hasTable('roles')) {
            DB::table('roles')->whereIn('key', ['dispatcher'])->delete();

            // Strip removed modules from remaining role permissions.
            $roleKeyColumn = Schema::hasColumn('roles', 'key') ? 'key' : (Schema::hasColumn('roles', 'id') ? 'id' : null);
            $roles = DB::table('roles')->get();
            foreach ($roles as $role) {
                $permissions = json_decode((string) ($role->permissions ?? '{}'), true);
                if (!is_array($permissions)) {
                    continue;
                }
                unset($permissions['dispatch'], $permissions['call_center']);

                $query = DB::table('roles');
                if (isset($role->key)) {
                    $query->where('key', $role->key);
                } elseif (isset($role->id)) {
                    $query->where('id', $role->id);
                } else {
                    continue;
                }

                $query->update([
                    'permissions' => json_encode($permissions),
                    'updated_at' => now(),
                ]);
            }
        }

        // Remove dispatch artifacts.
        if (Schema::hasTable('dispatch_offers')) {
            Schema::drop('dispatch_offers');
        }

        if (Schema::hasTable('rides')) {
            $cols = [
                'dispatch_stage',
                'dispatch_radius_km',
                'dispatch_stage_expires_at',
                'dispatch_search_started_at',
                'dispatch_last_notified_at',
            ];
            $drop = array_values(array_filter($cols, fn ($c) => Schema::hasColumn('rides', $c)));
            if ($drop !== []) {
                Schema::table('rides', function ($table) use ($drop) {
                    // SQLite cannot drop an indexed column until its indexes are removed.
                    if (DB::getDriverName() === 'sqlite') {
                        foreach (['rides_dispatch_stage_index', 'rides_dispatch_stage_expires_at_index'] as $index) {
                            if (Schema::hasIndex('rides', $index)) {
                                $table->dropIndex($index);
                            }
                        }
                    }
                    $table->dropColumn($drop);
                });
            }
        }

        // Clear operational/demo data; keep admins, companies, roles, places, settings.
        $clearTables = [
            'personal_access_tokens',
            'trip_route_points',
            'sos_alerts',
            'driver_notifications',
            'driver_documents',
            'driver_vehicles',
            'driver_settings',
            'driver_availability',
            'support_tickets',
            'ticket_notes',
            'notification_campaigns',
            'notification_templates',
            'notifications',
            'audit_logs',
            'transactions',
            'payout_requests',
            'wallet_recharges',
            'wallet_transactions',
            'wallet_banks',
            'deliveries',
            'rides',
            'passengers',
            'drivers',
        ];

        foreach ($clearTables as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }

        // Keep only admin/call-center users.
        if (Schema::hasTable('users')) {
            DB::table('users')->whereNotIn('role', ['super_admin', 'company_admin', 'call_center'])->delete();
        }

        Schema::enableForeignKeyConstraints();
    }

    public function down(): void
    {
        // Irreversible cleanup migration.
    }
};
