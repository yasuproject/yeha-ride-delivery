<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            if (!Schema::hasColumn('rides', 'dispatch_stage')) {
                $table->string('dispatch_stage', 32)->nullable()->after('status')->index();
            }
            if (!Schema::hasColumn('rides', 'dispatch_radius_km')) {
                $table->decimal('dispatch_radius_km', 6, 2)->nullable()->after('dispatch_stage');
            }
            if (!Schema::hasColumn('rides', 'dispatch_stage_expires_at')) {
                $table->timestamp('dispatch_stage_expires_at')->nullable()->after('dispatch_radius_km')->index();
            }
            if (!Schema::hasColumn('rides', 'dispatch_search_started_at')) {
                $table->timestamp('dispatch_search_started_at')->nullable()->after('dispatch_stage_expires_at');
            }
            if (!Schema::hasColumn('rides', 'dispatch_last_notified_at')) {
                $table->timestamp('dispatch_last_notified_at')->nullable()->after('dispatch_search_started_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            foreach (['dispatch_stage','dispatch_radius_km','dispatch_stage_expires_at','dispatch_search_started_at','dispatch_last_notified_at'] as $col) {
                if (Schema::hasColumn('rides', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
