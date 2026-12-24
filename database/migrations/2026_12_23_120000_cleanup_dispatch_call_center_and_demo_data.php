<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Production-safe cleanup: only remove the retired dispatcher role/accounts.
        // Do NOT truncate operational tables (drivers, rides, passengers, wallet_*)
        // and do NOT strip call_center permissions here — that would wipe live data.
        if (Schema::hasTable('users')) {
            DB::table('users')->whereIn('role', ['dispatcher'])->delete();
        }

        if (Schema::hasTable('roles')) {
            $keyColumn = Schema::hasColumn('roles', 'key') ? 'key' : (Schema::hasColumn('roles', 'id') ? 'id' : null);
            if ($keyColumn !== null) {
                DB::table('roles')->where($keyColumn, 'dispatcher')->delete();
            }
        }
    }

    public function down(): void
    {
        // Irreversible cleanup migration.
    }
};
