<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No-op: keep dispatch_offers table for telephone dispatch center
    }

    public function down(): void
    {
        // No-op
    }
};
