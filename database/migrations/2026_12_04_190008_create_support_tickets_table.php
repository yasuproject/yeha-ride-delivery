<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('ticket_number')->unique();
            $table->string('company_id')->index();
            $table->string('subject');
            $table->string('category');
            $table->string('reporter_type');
            $table->string('reporter_name');
            $table->string('reporter_phone');
            $table->string('assigned_to')->nullable();
            $table->string('priority')->default('medium');
            $table->string('status')->default('open');
            $table->string('ride_reference')->nullable();
            $table->timestamps();
        });

        Schema::create('ticket_notes', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('support_ticket_id')->index();
            $table->string('author_name');
            $table->string('author_role');
            $table->text('content');
            $table->boolean('is_internal')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_notes');
        Schema::dropIfExists('support_tickets');
    }
};
