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
            if (Schema::hasColumn('drivers', 'insurance_image')) {
                $table->dropColumn('insurance_image');
            }
            if (Schema::hasColumn('drivers', 'business_license_image')) {
                $table->dropColumn('business_license_image');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'insurance_image')) {
                $table->string('insurance_image')->nullable()->after('driver_license_image');
            }
            if (!Schema::hasColumn('drivers', 'business_license_image')) {
                $table->string('business_license_image')->nullable()->after('insurance_image');
            }
        });
    }
};
