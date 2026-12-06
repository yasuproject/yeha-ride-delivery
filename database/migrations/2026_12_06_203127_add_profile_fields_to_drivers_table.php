<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->string('first_name')->nullable()->after('company_id');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('driving_license_number')->nullable()->after('plate_number');
            $table->json('service_types')->nullable()->after('vehicle_type'); // ["ride","delivery","carwash"]
            $table->string('car_image')->nullable()->after('avatar_url');
            $table->string('driver_license_image')->nullable()->after('car_image');
            $table->string('insurance_image')->nullable()->after('driver_license_image');
            $table->string('business_license_image')->nullable()->after('insurance_image');
            $table->string('libre_image')->nullable()->after('business_license_image');
            $table->string('national_id_front_image')->nullable()->after('libre_image');
            $table->string('national_id_back_image')->nullable()->after('national_id_front_image');
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->dropColumn([
                'first_name',
                'last_name',
                'driving_license_number',
                'service_types',
                'car_image',
                'driver_license_image',
                'insurance_image',
                'business_license_image',
                'libre_image',
                'national_id_front_image',
                'national_id_back_image',
            ]);
        });
    }
};
