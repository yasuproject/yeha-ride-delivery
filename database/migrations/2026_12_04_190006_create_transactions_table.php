<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('reference')->unique();
            $table->string('company_id')->index();
            $table->string('type');
            $table->string('direction');
            $table->decimal('amount', 12, 2);
            $table->string('currency')->default('ETB');
            $table->string('payment_method');
            $table->string('party_name');
            $table->string('party_role');
            $table->string('status')->default('completed');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
