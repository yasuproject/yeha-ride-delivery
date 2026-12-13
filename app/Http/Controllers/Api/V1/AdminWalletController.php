<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverWallet;
use App\Models\WalletAuditLog;
use App\Models\WalletBank;
use App\Models\WalletRechargeRequest;
use App\Models\WalletSetting;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

class AdminWalletController extends Controller
{
    public function overview(Request $request, WalletService $wallets): JsonResponse
    {
        $companyId = $this->tenantId($request);
        $walletQ = DriverWallet::query();
        $rechargeQ = WalletRechargeRequest::query();
        if ($companyId) { $walletQ->where('company_id', $companyId); $rechargeQ->where('company_id', $companyId); }
        $settings = $wallets->settingsFor($companyId);
        $min = (float) $settings->minimum_trip_wallet_balance;
        $warn = (float) $settings->low_balance_warning;
        return response()->json(['data' => [
            'totalWalletBalances' => round((float) $walletQ->sum('available_balance'), 2),
            'totalPendingRechargeAmount' => round((float) (clone $rechargeQ)->where('status', 'PENDING')->sum('amount'), 2),
            'totalApprovedDeposits' => round((float) (clone $rechargeQ)->where('status', 'APPROVED')->sum('amount'), 2),
            'totalCommissionCollected' => round((float) (clone $walletQ)->sum('total_commission_deducted'), 2),
            'driversBelowMinimum' => (clone $walletQ)->where('available_balance', '<', $min)->count(),
            'pendingRechargeRequests' => (clone $rechargeQ)->where('status', 'PENDING')->count(),
            'lowBalanceDrivers' => (clone $walletQ)->where('available_balance', '<', $warn)->where('available_balance', '>=', $min)->count(),
        ]]);
    }

    public function recharges(Request $request): JsonResponse
    {
        $q = WalletRechargeRequest::query()->orderByDesc('created_at');
        if ($companyId = $this->tenantId($request)) $q->where('company_id', $companyId);
        if ($status = $request->query('status')) $q->where('status', strtoupper((string) $status));
        $items = $q->limit(300)->get();
        $driverIds = $items->pluck('driver_id')->filter()->unique()->values();
        $drivers = Driver::whereIn('id', $driverIds)->get()->keyBy('id');
        $banks = WalletBank::whereIn('id', $items->pluck('bank_id')->filter()->unique()->values())->get()->keyBy('id');
        return response()->json(['data' => $items->map(function ($r) use ($drivers, $banks) {
            $d = $drivers->get($r->driver_id);
            $b = $banks->get($r->bank_id);
            $arr = $r->toApiArray();
            $arr['driverName'] = $d?->name;
            $arr['driverPhone'] = $d?->phone;
            $arr['bankName'] = $b?->bank_name ?? ($r->meta['bankName'] ?? null);
            return $arr;
        })->values()]);
    }

    public function approve(Request $request, string $id, WalletService $wallets): JsonResponse
    {
        $recharge = WalletRechargeRequest::findOrFail($id);
        try {
            $updated = $wallets->approveRecharge($recharge, (string) ($request->user()->id ?? 'admin'));
            return response()->json(['data' => $updated->toApiArray()]);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function reject(Request $request, string $id, WalletService $wallets): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $recharge = WalletRechargeRequest::findOrFail($id);
        try {
            $updated = $wallets->rejectRecharge($recharge, (string) ($request->user()->id ?? 'admin'), $data['reason']);
            return response()->json(['data' => $updated->toApiArray()]);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function driverWallets(Request $request): JsonResponse
    {
        $q = Driver::query()->orderBy('name');
        if ($companyId = $this->tenantId($request)) $q->where('company_id', $companyId);
        $drivers = $q->get();
        $wallets = DriverWallet::whereIn('driver_id', $drivers->pluck('id'))->get()->keyBy('driver_id');
        return response()->json(['data' => $drivers->map(function ($d) use ($wallets) {
            $w = $wallets->get($d->id);
            $arr = $d->toApiArray();
            $arr['walletBalance'] = round((float) ($w->available_balance ?? $d->wallet_balance ?? 0), 2);
            $arr['totalDeposited'] = round((float) ($w->total_deposited ?? 0), 2);
            $arr['totalCommissionDeducted'] = round((float) ($w->total_commission_deducted ?? 0), 2);
            return $arr;
        })->values()]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $q = WalletTransaction::query()->orderByDesc('created_at');
        if ($companyId = $this->tenantId($request)) $q->where('company_id', $companyId);
        if ($driverId = $request->query('driverId')) $q->where('driver_id', $driverId);
        if ($type = $request->query('type')) $q->where('type', $type);
        return response()->json(['data' => $q->limit(500)->get()->map(fn ($t) => $t->toApiArray())->values()]);
    }

    public function settings(Request $request, WalletService $wallets): JsonResponse
    {
        $s = $wallets->settingsFor($this->tenantId($request));
        return response()->json(['data' => $s->toApiArray()]);
    }

    public function updateSettings(Request $request, WalletService $wallets): JsonResponse
    {
        $data = $request->validate([
            'minimumRechargeAmount' => ['sometimes','numeric','min:0'],
            'minimumTripWalletBalance' => ['sometimes','numeric','min:0'],
            'companyCommissionPercentage' => ['sometimes','numeric','min:0','max:100'],
            'walletEnabled' => ['sometimes','boolean'],
            'automaticCommissionDeduction' => ['sometimes','boolean'],
            'lowBalanceWarning' => ['sometimes','numeric','min:0'],
            'allowReceiptUpload' => ['sometimes','boolean'],
        ]);
        $companyId = $this->tenantId($request);
        $s = $wallets->settingsFor($companyId);
        $map = [
            'minimumRechargeAmount' => 'minimum_recharge_amount',
            'minimumTripWalletBalance' => 'minimum_trip_wallet_balance',
            'companyCommissionPercentage' => 'company_commission_percentage',
            'walletEnabled' => 'wallet_enabled',
            'automaticCommissionDeduction' => 'automatic_commission_deduction',
            'lowBalanceWarning' => 'low_balance_warning',
            'allowReceiptUpload' => 'allow_receipt_upload',
        ];
        foreach ($map as $in => $col) if (array_key_exists($in, $data)) $s->{$col} = $data[$in];
        if (! $s->exists) $s->id = 'wset_' . Str::lower(Str::random(10));
        $s->company_id = $companyId;
        $s->save();
        return response()->json(['data' => $s->fresh()->toApiArray()]);
    }

    public function banks(Request $request): JsonResponse
    {
        $q = WalletBank::query()->orderBy('display_order')->orderBy('bank_name');
        if ($companyId = $this->tenantId($request)) $q->where(function ($qq) use ($companyId) { $qq->whereNull('company_id')->orWhere('company_id', $companyId); });
        return response()->json(['data' => $q->get()->map(fn ($b) => $b->toApiArray())->values()]);
    }

    public function storeBank(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bankName' => ['required','string','max:150'],
            'accountHolderName' => ['required','string','max:150'],
            'accountNumber' => ['required','string','max:100'],
            'paymentInstructions' => ['nullable','string','max:2000'],
            'logoUrl' => ['nullable','string','max:500'],
            'isActive' => ['sometimes','boolean'],
            'displayOrder' => ['sometimes','integer','min:0'],
        ]);
        $bank = WalletBank::create([
            'id' => 'wbank_' . Str::lower(Str::random(10)),
            'company_id' => $this->tenantId($request),
            'bank_name' => $data['bankName'],
            'account_holder_name' => $data['accountHolderName'],
            'account_number' => $data['accountNumber'],
            'payment_instructions' => $data['paymentInstructions'] ?? null,
            'logo_url' => $data['logoUrl'] ?? null,
            'is_active' => $data['isActive'] ?? true,
            'display_order' => $data['displayOrder'] ?? 0,
        ]);
        return response()->json(['data' => $bank->toApiArray()], 201);
    }

    public function updateBank(Request $request, string $id): JsonResponse
    {
        $bank = WalletBank::findOrFail($id);
        $data = $request->validate([
            'bankName' => ['sometimes','string','max:150'],
            'accountHolderName' => ['sometimes','string','max:150'],
            'accountNumber' => ['sometimes','string','max:100'],
            'paymentInstructions' => ['nullable','string','max:2000'],
            'logoUrl' => ['nullable','string','max:500'],
            'isActive' => ['sometimes','boolean'],
            'displayOrder' => ['sometimes','integer','min:0'],
        ]);
        $map = ['bankName'=>'bank_name','accountHolderName'=>'account_holder_name','accountNumber'=>'account_number','paymentInstructions'=>'payment_instructions','logoUrl'=>'logo_url','isActive'=>'is_active','displayOrder'=>'display_order'];
        foreach ($map as $in=>$col) if (array_key_exists($in,$data)) $bank->{$col} = $data[$in];
        $bank->save();
        return response()->json(['data' => $bank->fresh()->toApiArray()]);
    }

    public function deleteBank(string $id): JsonResponse
    {
        $bank = WalletBank::findOrFail($id);
        $hasDeps = WalletRechargeRequest::where('bank_id', $bank->id)->exists();
        if ($hasDeps) return response()->json(['ok'=>false,'message'=>'This bank has recharge requests and cannot be deleted. Deactivate it instead.'], 422);
        $bank->delete();
        return response()->json(['ok' => true]);
    }
}
