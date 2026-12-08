<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the legacy payout/bank columns that used to live on the drivers
 * table. Financial records (transactions, payout_requests) are untouched.
 *
 * The emergency contact gains a `relationship` column so the driver app can
 * display name + phone + relationship without mixing those fields with city
 * or payout data. The migration is fully reversible.
 */
return new class extends Migration
{
    private const PAYOUT_COLUMNS = [
        'payout_method',
        'payout_account_name',
        'payout_account_number',
        'bank_name',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('drivers', 'emergency_contact_relation')) {
            Schema::table('drivers', function (Blueprint $table) {
                $table->string('emergency_contact_relation', 60)
                    ->nullable()
                    ->after('emergency_contact_phone');
            });
        }

        if (! Schema::hasColumn('drivers', 'api_token_hash')) {
            Schema::table('drivers', function (Blueprint $table) {
                $table->string('api_token_hash', 64)
                    ->nullable()
                    ->index()
                    ->after('password');
            });
        }

        foreach (self::PAYOUT_COLUMNS as $column) {
            if (Schema::hasColumn('drivers', $column)) {
                Schema::table('drivers', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('drivers', 'emergency_contact_relation')) {
            Schema::table('drivers', function (Blueprint $table) {
                $table->dropColumn('emergency_contact_relation');
            });
        }

        if (Schema::hasColumn('drivers', 'api_token_hash')) {
            Schema::table('drivers', function (Blueprint $table) {
                $table->dropColumn('api_token_hash');
            });
        }

        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'payout_method')) {
                $table->string('payout_method')->nullable();
            }
            if (! Schema::hasColumn('drivers', 'payout_account_name')) {
                $table->string('payout_account_name')->nullable();
            }
            if (! Schema::hasColumn('drivers', 'payout_account_number')) {
                $table->string('payout_account_number')->nullable();
            }
            if (! Schema::hasColumn('drivers', 'bank_name')) {
                $table->string('bank_name')->nullable();
            }
        });
    }
};
