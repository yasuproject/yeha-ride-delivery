<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fare_settings', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('category')->unique();
            $table->string('label');
            $table->decimal('base_fare', 10, 2)->default(130);
            $table->decimal('per_km', 10, 2)->default(40);
            $table->decimal('per_minute', 10, 2)->default(3);
            $table->decimal('minimum_fare', 10, 2)->default(130);
            $table->decimal('commission_percent', 5, 2)->default(15);
            $table->string('currency', 8)->default('ETB');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();

        // Default pricing required by the start-trip specification.
        DB::table('fare_settings')->updateOrInsert(
            ['category' => 'ride_standard'],
            [
                'id' => 'fare_ride_standard',
                'label' => 'Standard ride',
                'base_fare' => 130,
                'per_km' => 40,
                'per_minute' => 3,
                'minimum_fare' => 130,
                'commission_percent' => 15,
                'currency' => 'ETB',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        // Placeholder category so future vehicle types can be priced without a
        // schema change. It stays inactive until operations enables it.
        DB::table('fare_settings')->updateOrInsert(
            ['category' => 'ride_comfort'],
            [
                'id' => 'fare_ride_comfort',
                'label' => 'Comfort ride',
                'base_fare' => 160,
                'per_km' => 48,
                'per_minute' => 4,
                'minimum_fare' => 160,
                'commission_percent' => 15,
                'currency' => 'ETB',
                'is_active' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('fare_settings');
    }
};
