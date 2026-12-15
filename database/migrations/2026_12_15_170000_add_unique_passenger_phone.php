<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('passengers')) {
            return;
        }

        $duplicate = DB::table('passengers')
            ->select('phone')
            ->whereNotNull('phone')
            ->groupBy('phone')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate) {
            throw new RuntimeException('Cannot add a unique passenger phone index because duplicate phone numbers already exist.');
        }

        $indexes = collect(Schema::getIndexes('passengers'))->pluck('name');
        if (! $indexes->contains('passengers_phone_unique')) {
            Schema::table('passengers', function (Blueprint $table) {
                $table->unique('phone', 'passengers_phone_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('passengers')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('passengers'))->pluck('name');
        if ($indexes->contains('passengers_phone_unique')) {
            Schema::table('passengers', function (Blueprint $table) {
                $table->dropUnique('passengers_phone_unique');
            });
        }
    }
};
