<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'first_login_verified_at')) {
                $table->timestamp('first_login_verified_at')->nullable()->after('api_token_hash');
            }
        });

        // Do not lock out already-approved existing drivers.
        DB::table('drivers')
            ->where('verification_status', 'approved')
            ->whereNull('first_login_verified_at')
            ->update(['first_login_verified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'first_login_verified_at')) {
                $table->dropColumn('first_login_verified_at');
            }
        });
    }
};
