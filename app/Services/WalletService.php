<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\DriverWallet;
use App\Models\Ride;
use App\Models\WalletAuditLog;
use App\Models\WalletBank;
use App\Models\WalletRechargeRequest;
use App\Models\WalletSetting;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use App\Services\FcmService;

class WalletService
{
    public function settingsFor(?string $companyId): WalletSetting
    {
        $existing = WalletSetting::where('company_id', $companyId)->first();
        if ($existing) return $existing;
        $global = WalletSetting::whereNull('company_id')->first();
        if ($global) return $global;
        return WalletSetting::create([
            'id' => 'wset_' . Str::lower(Str::random(10)),
            'company_id' => null,
            'minimum_recharge_amount' => 2000,
            'minimum_trip_wallet_balance' => 200,
            'company_commission_percentage' => 15,
            'wallet_enabled' => true,
            'automatic_commission_deduction' => true,
            'low_balance_warning' => 300,
            'allow_receipt_upload' => true,
        ]);
    }

    public function ensureWallet(Driver $driver): DriverWallet
    {
        $wallet = DriverWallet::where('driver_id', $driver->id)->lockForUpdate()->first();
        if ($wallet) return $wallet;
        $wallet = DriverWallet::create([
            'id' => 'wal_' . Str::lower(Str::random(10)),
            'driver_id' => $driver->id,
            'company_id' => $driver->company_id,
            'available_balance' => (float) ($driver->wallet_balance ?? 0),
            'total_deposited' => 0,
            'total_commission_deducted' => 0,
            'currency' => 'ETB',
            'status' => 'active',
        ]);
        return $wallet;
    }

    /** @return array<string,mixed> */
    public function summary(Driver $driver): array
    {
        return DB::transaction(function () use ($driver) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $wallet = $this->ensureWallet($driver);
            $this->syncDriverBalance($driver, $wallet);
            $settings = $this->settingsFor($driver->company_id);
            $pending = WalletRechargeRequest::where('driver_id', $driver->id)->where('status', 'PENDING')->sum('amount');
            $txCount = WalletTransaction::where('driver_id', $driver->id)->count();
            $balance = (float) $wallet->available_balance;
            $min = (float) $settings->minimum_trip_wallet_balance;
            $warn = (float) $settings->low_balance_warning;
            $status = $balance < $min ? 'insufficient' : ($balance < $warn ? 'low' : 'healthy');
            return [
                'wallet' => $wallet->fresh()->toApiArray(),
                'availableBalance' => round($balance, 2),
                'totalDeposited' => round((float) $wallet->total_deposited, 2),
                'totalCommissionDeducted' => round((float) $wallet->total_commission_deducted, 2),
                'pendingRechargeAmount' => round((float) $pending, 2),
                'transactionsCount' => $txCount,
                'status' => $status,
                'currency' => $wallet->currency ?? 'ETB',
                'settings' => [
                    'minimumRechargeAmount' => round((float) $settings->minimum_recharge_amount, 2),
                    'minimumTripWalletBalance' => round((float) $settings->minimum_trip_wallet_balance, 2),
                    'companyCommissionPercentage' => round((float) $settings->company_commission_percentage, 2),
                    'walletEnabled' => (bool) $settings->wallet_enabled,
                    'automaticCommissionDeduction' => (bool) $settings->automatic_commission_deduction,
                    'lowBalanceWarning' => round((float) $settings->low_balance_warning, 2),
                    'allowReceiptUpload' => (bool) $settings->allow_receipt_upload,
                ],
            ];
        });
    }

    public function assertCanStartTrip(Driver $driver): void
    {
        DB::transaction(function () use ($driver) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $wallet = $this->ensureWallet($driver);
            $this->syncDriverBalance($driver, $wallet);
            $settings = $this->settingsFor($driver->company_id);
            if (! $settings->wallet_enabled) return;
            $min = (float) $settings->minimum_trip_wallet_balance;
            $balance = (float) $wallet->available_balance;
            if ($balance < $min) {
                throw new RuntimeException('INSUFFICIENT_WALLET_BALANCE|' . $min . '|' . $balance);
            }
        });
    }

    /** @param array<string,mixed> $data */
    public function createRecharge(Driver $driver, array $data): WalletRechargeRequest
    {
        return DB::transaction(function () use ($driver, $data) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $wallet = $this->ensureWallet($driver);
            $settings = $this->settingsFor($driver->company_id);
            $amount = round((float) $data['amount'], 2);
            $min = (float) $settings->minimum_recharge_amount;
            if ($amount < $min) {
                throw new RuntimeException('MIN_RECHARGE|' . $min);
            }
            $bank = WalletBank::where('id', $data['bankId'])->where('is_active', true)->first();
            if (! $bank) throw new RuntimeException('BANK_NOT_FOUND');
            $ref = trim((string) ($data['transactionReference'] ?? ''));
            if ($ref !== '') {
                $exists = WalletRechargeRequest::where('driver_id', $driver->id)->where('transaction_reference', $ref)->exists();
                if ($exists) throw new RuntimeException('DUPLICATE_REFERENCE');
            }
            $request = WalletRechargeRequest::create([
                'id' => 'wr_' . Str::lower(Str::random(12)),
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'bank_id' => $bank->id,
                'amount' => $amount,
                'currency' => 'ETB',
                'transaction_reference' => $ref ?: null,
                'receipt_url' => $data['receiptUrl'] ?? null,
                'status' => 'PENDING',
                'submitted_by' => $driver->id,
                'submitted_at' => now(),
                'meta' => ['bankName' => $bank->bank_name, 'accountNumber' => $bank->account_number],
            ]);
            $this->audit($driver->company_id, $driver->id, $driver->id, 'driver', 'recharge_submitted', 'wallet_recharge_request', $request->id, null, $request->toArray(), null);
            $this->notify($driver, 'Recharge request submitted', 'Your recharge request of ' . number_format($amount, 2) . ' ETB is pending admin approval.', 'wallet', ['requestId' => $request->id, 'status' => 'PENDING']);
            app(FcmService::class)->sendToAdmins('New wallet deposit request', ($driver->name ?: 'Driver') . ' submitted ' . number_format($amount, 2) . ' ETB recharge request.', ['type' => 'wallet_recharge', 'requestId' => $request->id, 'driverId' => $driver->id, 'status' => 'PENDING']);
            return $request;
        });
    }

    public function approveRecharge(WalletRechargeRequest $request, string $adminId): WalletRechargeRequest
    {
        $result = DB::transaction(function () use ($request, $adminId) {
            $request = WalletRechargeRequest::where('id', $request->id)->lockForUpdate()->firstOrFail();
            if ($request->status === 'APPROVED') {
                return ['request' => $request, 'already' => true];
            }
            if ($request->status !== 'PENDING') throw new RuntimeException('INVALID_STATUS');

            $driver = Driver::where('id', $request->driver_id)->lockForUpdate()->firstOrFail();
            $wallet = $this->ensureWallet($driver);
            $before = $wallet->toArray();
            $prev = (float) $wallet->available_balance;
            $amount = (float) $request->amount;
            $new = round($prev + $amount, 2);
            $wallet->available_balance = $new;
            $wallet->total_deposited = round((float) $wallet->total_deposited + $amount, 2);
            $wallet->save();
            $this->syncDriverBalance($driver, $wallet);

            $request->status = 'APPROVED';
            $request->reviewed_by = $adminId;
            $request->reviewed_at = now();
            $request->save();

            $tx = $this->createTransaction([
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'wallet_id' => $wallet->id,
                'type' => 'RECHARGE_APPROVED',
                'amount' => $amount,
                'previous_balance' => $prev,
                'new_balance' => $new,
                'reference_type' => 'wallet_recharge_request',
                'reference_id' => $request->id,
                'status' => 'completed',
                'description' => 'Wallet recharge approved',
                'meta' => ['bankId' => $request->bank_id, 'transactionReference' => $request->transaction_reference],
            ]);
            $this->audit($driver->company_id, $driver->id, $adminId, 'admin', 'recharge_approved', 'wallet_recharge_request', $request->id, $before, $wallet->fresh()->toArray(), null);

            $locale = $this->driverLocale((string) $driver->id);
            $msg = $this->walletApprovedMessage($amount, $locale);
            $this->notify($driver, $msg['title'], $msg['body'], 'wallet', [
                'requestId' => $request->id,
                'transactionId' => $tx->id ?? null,
                'status' => 'APPROVED',
                'balance' => $new,
            ]);

            return [
                'request' => $request->fresh(),
                'already' => false,
                'driver' => $driver,
                'amount' => $amount,
                'newBalance' => $new,
                'transactionId' => $tx->id ?? null,
                'title' => $msg['title'],
                'body' => $msg['body'],
            ];
        });

        if (!($result['already'] ?? false)) {
            // Dispatch after successful commit. Delivery failures must not roll back approval.
            $payload = [
                'type' => 'wallet_deposit_approved',
                'deposit_id' => (string) $result['request']->id,
                'transaction_id' => (string) ($result['transactionId'] ?? ''),
                'amount' => (string) $result['request']->amount,
                'status' => 'APPROVED',
                'screen' => 'wallet',
                'currency' => (string) ($result['request']->currency ?: 'ETB'),
                'balance' => (string) $result['newBalance'],
            ];
            DB::afterCommit(function () use ($result, $payload) {
                $job = new \App\Jobs\SendPushNotificationJob(
                    'driver',
                    (string) $result['driver']->id,
                    (string) $result['title'],
                    (string) $result['body'],
                    $payload
                );
                // Reliable on cPanel/shared hosting: send now when no queue worker is configured.
                if (config('queue.default') === 'sync') {
                    dispatch_sync($job);
                } else {
                    dispatch($job);
                }
            });
        }

        return $result['request'];
    }

    private function driverLocale(string $driverId): string
    {
        try {
            $locale = \App\Models\DeviceToken::where('owner_type', 'driver')
                ->where('owner_id', $driverId)
                ->whereNotNull('locale')
                ->orderByDesc('last_seen_at')
                ->value('locale');
            return is_string($locale) && $locale !== '' ? strtolower($locale) : 'en';
        } catch (\Throwable $e) {
            return 'en';
        }
    }

    /** @return array{title:string,body:string} */
    private function walletApprovedMessage(float $amount, string $locale): array
    {
        $amt = number_format($amount, 2);
        return match ($locale) {
            'am' => [
                'title' => '???? ??? ????! ??',
                'body' => "?{$amt} ?? ???? ???? ??? ?? ???? ?? ??????",
            ],
            'ti' => [
                'title' => '?? ??? ???? ???! ??',
                'body' => "?? {$amt} ?? ???? ???? ??? ?? ???? ??? ???? ???",
            ],
            default => [
                'title' => 'Wallet Recharge Approved! ??',
                'body' => "Your wallet recharge of {$amt} ETB has been approved and credited to your wallet.",
            ],
        };
    }

    public function rejectRecharge(WalletRechargeRequest $request, string $adminId, string $reason): WalletRechargeRequest
    {
        return DB::transaction(function () use ($request, $adminId, $reason) {
            $request = WalletRechargeRequest::where('id', $request->id)->lockForUpdate()->firstOrFail();
            if ($request->status === 'REJECTED') return $request;
            if ($request->status !== 'PENDING') throw new RuntimeException('INVALID_STATUS');
            $driver = Driver::where('id', $request->driver_id)->lockForUpdate()->firstOrFail();
            $wallet = $this->ensureWallet($driver);
            $prev = (float) $wallet->available_balance;
            $request->status = 'REJECTED';
            $request->reviewed_by = $adminId;
            $request->reviewed_at = now();
            $request->rejection_reason = $reason;
            $request->save();

            $this->createTransaction([
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'wallet_id' => $wallet->id,
                'type' => 'RECHARGE_REJECTED',
                'amount' => (float) $request->amount,
                'previous_balance' => $prev,
                'new_balance' => $prev,
                'reference_type' => 'wallet_recharge_request',
                'reference_id' => $request->id,
                'status' => 'rejected',
                'description' => 'Wallet recharge rejected: ' . $reason,
                'meta' => ['reason' => $reason],
            ]);
            $this->audit($driver->company_id, $driver->id, $adminId, 'admin', 'recharge_rejected', 'wallet_recharge_request', $request->id, ['status' => 'PENDING'], ['status' => 'REJECTED', 'reason' => $reason], $reason);
            $this->notify($driver, 'Recharge rejected', 'Your recharge request was rejected. Reason: ' . $reason, 'wallet', ['requestId' => $request->id, 'status' => 'REJECTED', 'reason' => $reason]);
            app(FcmService::class)->sendToOwner('driver', $driver->id, 'Wallet recharge rejected', 'Your recharge request was rejected. Reason: ' . $reason, ['type' => 'wallet_recharge', 'requestId' => $request->id, 'status' => 'REJECTED']);
            return $request->fresh();
        });
    }

    public function deductCommissionForRide(Ride $ride): ?WalletTransaction
    {
        if (($ride->status ?? '') !== 'completed') return null;
        $driverId = $ride->driver_id;
        if (! $driverId) return null;
        return DB::transaction(function () use ($ride, $driverId) {
            $existing = WalletTransaction::where('type', 'COMMISSION_DEDUCTION')
                ->where('reference_type', 'ride')
                ->where('reference_id', $ride->id)
                ->lockForUpdate()
                ->first();
            if ($existing) return $existing;

            $driver = Driver::where('id', $driverId)->lockForUpdate()->firstOrFail();
            $wallet = $this->ensureWallet($driver);
            $settings = $this->settingsFor($driver->company_id);
            if (! $settings->wallet_enabled || ! $settings->automatic_commission_deduction) return null;

            $amount = round((float) ($ride->commission_amount ?? 0), 2);
            $prev = round((float) $wallet->available_balance, 2);
            $new = round($prev - $amount, 2); // allow going below min after started trip; no unauthorized negative beyond actual math
            $wallet->available_balance = $new;
            $wallet->total_commission_deducted = round((float) $wallet->total_commission_deducted + $amount, 2);
            $wallet->save();
            $this->syncDriverBalance($driver, $wallet);

            $txn = $this->createTransaction([
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'wallet_id' => $wallet->id,
                'type' => 'COMMISSION_DEDUCTION',
                'amount' => $amount,
                'previous_balance' => $prev,
                'new_balance' => $new,
                'reference_type' => 'ride',
                'reference_id' => $ride->id,
                'status' => 'completed',
                'description' => 'Commission deducted for completed trip ' . ($ride->reference ?? $ride->id),
                'meta' => ['rideId' => $ride->id, 'fareAmount' => $ride->fare_amount, 'commissionAmount' => $amount],
            ]);

            $this->audit($driver->company_id, $driver->id, 'system', 'system', 'commission_deducted', 'ride', $ride->id, ['balance' => $prev], ['balance' => $new], null);
            $this->notify($driver, 'Commission deducted', 'Trip commission of ' . number_format($amount, 2) . ' ETB was deducted from your wallet.', 'wallet', ['rideId' => $ride->id, 'amount' => $amount, 'balance' => $new]);
            $this->maybeLowBalanceNotification($driver, $wallet->fresh(), $settings);
            return $txn;
        });
    }

    private function maybeLowBalanceNotification(Driver $driver, DriverWallet $wallet, WalletSetting $settings): void
    {
        $balance = (float) $wallet->available_balance;
        $min = (float) $settings->minimum_trip_wallet_balance;
        $warn = (float) $settings->low_balance_warning;
        if ($balance < $min) {
            $recent = DriverNotification::where('driver_id', $driver->id)->where('category', 'wallet')->where('title', 'Insufficient wallet balance')->where('created_at', '>=', now()->subHours(6))->exists();
            if (! $recent) $this->notify($driver, 'Insufficient wallet balance', 'Your wallet balance is below ' . number_format($min, 2) . ' ETB. Recharge to start receiving new trips.', 'wallet', ['balance' => $balance, 'min' => $min]);
        } elseif ($balance < $warn) {
            $recent = DriverNotification::where('driver_id', $driver->id)->where('category', 'wallet')->where('title', 'Low wallet balance')->where('created_at', '>=', now()->subHours(6))->exists();
            if (! $recent) $this->notify($driver, 'Low wallet balance', 'Your wallet balance is low. Please recharge soon.', 'wallet', ['balance' => $balance, 'warn' => $warn]);
        }
    }

    /** @param array<string,mixed> $attrs */
    private function createTransaction(array $attrs): WalletTransaction
    {
        $attrs['id'] = $attrs['id'] ?? ('wtx_' . Str::lower(Str::random(12)));
        return WalletTransaction::create($attrs);
    }

    private function syncDriverBalance(Driver $driver, DriverWallet $wallet): void
    {
        $driver->wallet_balance = round((float) $wallet->available_balance, 2);
        $driver->save();
    }

    private function audit(?string $companyId, ?string $driverId, ?string $actorId, ?string $actorRole, string $action, ?string $refType, ?string $refId, $before, $after, ?string $reason): void
    {
        WalletAuditLog::create([
            'id' => 'walog_' . Str::lower(Str::random(12)),
            'company_id' => $companyId,
            'driver_id' => $driverId,
            'actor_id' => $actorId,
            'actor_role' => $actorRole,
            'action' => $action,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'before' => is_array($before) ? $before : null,
            'after' => is_array($after) ? $after : null,
            'reason' => $reason,
        ]);
    }

    /** @param array<string,mixed> $data */
    private function notify(Driver $driver, string $title, string $body, string $category, array $data = []): void
    {
        try {
            DriverNotification::create([
                'id' => 'dnt_' . Str::lower(Str::random(12)),
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'title' => $title,
                'body' => $body,
                'category' => $category,
                'type' => 'info',
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
