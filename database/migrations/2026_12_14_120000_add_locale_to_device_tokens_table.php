<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('device_tokens') && !Schema::hasColumn('device_tokens', 'locale')) {
            Schema::table('device_tokens', function (Blueprint $table) {
                $table->string('locale', 10)->nullable()->after('platform');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('device_tokens') && Schema::hasColumn('device_tokens', 'locale')) {
            Schema::table('device_tokens', function (Blueprint $table) {
                $table->dropColumn('locale');
            });
        }
    }
};
