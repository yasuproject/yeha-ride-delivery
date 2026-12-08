<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'emergency_contact_name')) {
                $table->string('emergency_contact_name')->nullable()->after('phone');
            }
            if (!Schema::hasColumn('drivers', 'emergency_contact_phone')) {
                $table->string('emergency_contact_phone')->nullable()->after('emergency_contact_name');
            }
            if (!Schema::hasColumn('drivers', 'payout_method')) {
                $table->string('payout_method')->nullable()->after('wallet_balance');
            }
            if (!Schema::hasColumn('drivers', 'payout_account_name')) {
                $table->string('payout_account_name')->nullable()->after('payout_method');
            }
            if (!Schema::hasColumn('drivers', 'payout_account_number')) {
                $table->string('payout_account_number')->nullable()->after('payout_account_name');
            }
            if (!Schema::hasColumn('drivers', 'bank_name')) {
                $table->string('bank_name')->nullable()->after('payout_account_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            foreach (['emergency_contact_name','emergency_contact_phone','payout_method','payout_account_name','payout_account_number','bank_name'] as $col) {
                if (Schema::hasColumn('drivers', $col)) $table->dropColumn($col);
            }
        });
    }
};
