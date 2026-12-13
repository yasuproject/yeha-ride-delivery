<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_wallets', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('driver_id')->unique();
            $table->string('company_id')->nullable()->index();
            $table->decimal('available_balance', 12, 2)->default(0);
            $table->decimal('total_deposited', 12, 2)->default(0);
            $table->decimal('total_commission_deducted', 12, 2)->default(0);
            $table->string('currency', 10)->default('ETB');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('wallet_banks', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('company_id')->nullable()->index();
            $table->string('bank_name');
            $table->string('account_holder_name');
            $table->string('account_number');
            $table->text('payment_instructions')->nullable();
            $table->string('logo_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();
        });

        Schema::create('wallet_recharge_requests', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('bank_id')->nullable()->index();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 10)->default('ETB');
            $table->string('transaction_reference')->nullable();
            $table->string('receipt_url')->nullable();
            $table->string('status')->default('PENDING')->index();
            $table->text('rejection_reason')->nullable();
            $table->string('submitted_by')->nullable();
            $table->string('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->unique(['driver_id', 'transaction_reference'], 'wallet_recharge_driver_ref_unique');
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('driver_id')->index();
            $table->string('company_id')->nullable()->index();
            $table->string('wallet_id')->nullable()->index();
            $table->string('type');
            $table->decimal('amount', 12, 2);
            $table->decimal('previous_balance', 12, 2)->default(0);
            $table->decimal('new_balance', 12, 2)->default(0);
            $table->string('reference_type')->nullable();
            $table->string('reference_id')->nullable();
            $table->string('status')->default('completed');
            $table->string('description')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['reference_type', 'reference_id']);
            $table->unique(['type', 'reference_type', 'reference_id'], 'wallet_txn_idempotent_unique');
        });

        Schema::create('wallet_settings', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('company_id')->nullable()->unique();
            $table->decimal('minimum_recharge_amount', 12, 2)->default(2000);
            $table->decimal('minimum_trip_wallet_balance', 12, 2)->default(200);
            $table->decimal('company_commission_percentage', 5, 2)->default(15);
            $table->boolean('wallet_enabled')->default(true);
            $table->boolean('automatic_commission_deduction')->default(true);
            $table->decimal('low_balance_warning', 12, 2)->default(300);
            $table->boolean('allow_receipt_upload')->default(true);
            $table->timestamps();
        });

        Schema::create('wallet_audit_logs', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('company_id')->nullable()->index();
            $table->string('driver_id')->nullable()->index();
            $table->string('actor_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('reference_type')->nullable();
            $table->string('reference_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_audit_logs');
        Schema::dropIfExists('wallet_settings');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallet_recharge_requests');
        Schema::dropIfExists('wallet_banks');
        Schema::dropIfExists('driver_wallets');
    }
};
