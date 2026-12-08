<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('places')->update(['is_suggested' => false]);
    }

    public function down(): void
    {
        // No-op for SQLite compatibility; default change is not critical.
    }
};
