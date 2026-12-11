<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            if (! Schema::hasColumn('rides', 'started_at')) {
                $table->timestamp('started_at')->nullable()->after('scheduled_for');
            }
            if (! Schema::hasColumn('rides', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('started_at');
            }
            if (! Schema::hasColumn('rides', 'actual_distance_km')) {
                $table->decimal('actual_distance_km', 10, 2)->nullable()->after('completed_at');
            }
            if (! Schema::hasColumn('rides', 'actual_duration_sec')) {
                $table->unsignedInteger('actual_duration_sec')->nullable()->after('actual_distance_km');
            }
            if (! Schema::hasColumn('rides', 'final_breakdown')) {
                $table->json('final_breakdown')->nullable()->after('actual_duration_sec');
            }
        });

        if (! Schema::hasTable('ride_track_points')) {
            Schema::create('ride_track_points', function (Blueprint $table) {
                $table->id();
                // Client generated id makes retried batches idempotent.
                $table->string('client_point_id', 80)->unique();
                $table->string('ride_id', 60)->index();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->decimal('accuracy', 8, 2)->nullable();
                $table->decimal('speed', 8, 2)->nullable();
                $table->decimal('heading', 8, 2)->nullable();
                $table->timestamp('recorded_at');
                $table->timestamps();

                $table->index(['ride_id', 'recorded_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_track_points');

        Schema::table('rides', function (Blueprint $table) {
            foreach (['final_breakdown', 'actual_duration_sec', 'actual_distance_km', 'completed_at', 'started_at'] as $column) {
                if (Schema::hasColumn('rides', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
