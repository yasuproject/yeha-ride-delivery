<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WalletBank;
use App\Models\WalletRechargeRequest;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class DriverWalletController extends Controller
{
    public function show(Request $request, WalletService $wallets): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        return response()->json(['data' => $wallets->summary($driver)]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $q = WalletTransaction::where('driver_id', $driver->id)->orderByDesc('created_at');
        if ($type = $request->query('type')) $q->where('type', $type);
        $items = $q->limit(200)->get();
        return response()->json(['data' => $items->map(fn ($t) => $t->toApiArray())->values()]);
    }

    public function banks(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $banks = WalletBank::where('is_active', true)
            ->where(function ($q) use ($driver) { $q->whereNull('company_id')->orWhere('company_id', $driver->company_id); })
            ->orderBy('display_order')->orderBy('bank_name')->get();
        return response()->json(['data' => $banks->map(fn ($b) => $b->toApiArray())->values()]);
    }

    public function recharges(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $items = WalletRechargeRequest::where('driver_id', $driver->id)->orderByDesc('created_at')->limit(100)->get();
        return response()->json(['data' => $items->map(fn ($r) => $r->toApiArray())->values()]);
    }

    public function recharge(Request $request, WalletService $wallets): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'bankId' => ['required', 'string'],
            'transactionReference' => ['nullable', 'string', 'max:120'],
            'receiptUrl' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $recharge = $wallets->createRecharge($driver, $data);
            return response()->json(['data' => $recharge->toApiArray()], 201);
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'MIN_RECHARGE|')) {
                $min = (float) explode('|', $msg)[1];
                return response()->json(['ok' => false, 'code' => 'MIN_RECHARGE', 'message' => 'Minimum recharge amount is ' . $min . ' ETB.', 'minimumRechargeAmount' => $min], 422);
            }
            if ($msg === 'DUPLICATE_REFERENCE') return response()->json(['ok' => false, 'code' => 'DUPLICATE_REFERENCE', 'message' => 'This payment reference was already submitted.'], 422);
            if ($msg === 'BANK_NOT_FOUND') return response()->json(['ok' => false, 'message' => 'Selected bank was not found.'], 422);
            throw $e;
        }
    }

    public function settings(Request $request, WalletService $wallets): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $s = $wallets->settingsFor($driver->company_id);
        return response()->json(['data' => [
            'minimumRechargeAmount' => round((float) $s->minimum_recharge_amount, 2),
            'minimumTripWalletBalance' => round((float) $s->minimum_trip_wallet_balance, 2),
            'companyCommissionPercentage' => round((float) $s->company_commission_percentage, 2),
            'walletEnabled' => (bool) $s->wallet_enabled,
            'automaticCommissionDeduction' => (bool) $s->automatic_commission_deduction,
            'lowBalanceWarning' => round((float) $s->low_balance_warning, 2),
            'allowReceiptUpload' => (bool) $s->allow_receipt_upload,
            'currency' => 'ETB',
        ]]);
    }
}
