<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PayoutRequest;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    public function transactions(Request $request): JsonResponse
    {
        $query = Transaction::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (Transaction $transaction) => $transaction->toApiArray()),
        ]);
    }

    public function payouts(Request $request): JsonResponse
    {
        $query = PayoutRequest::query()->orderByDesc('requested_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (PayoutRequest $payout) => $payout->toApiArray()),
        ]);
    }

    public function processPayout(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:approved,rejected'],
        ]);

        $payout = PayoutRequest::findOrFail($id);
        $payout->status = $data['action'];
        $payout->save();

        if ($data['action'] === 'approved') {
            Transaction::create([
                'id' => 'txn_'.now()->getTimestampMs(),
                'reference' => $this->uniqueReference('TXN-PAY'),
                'company_id' => $payout->company_id,
                'type' => 'driver_payout',
                'direction' => 'debit',
                'amount' => $payout->amount,
                'currency' => $payout->currency,
                'payment_method' => $payout->method,
                'party_name' => $payout->driver_name,
                'party_role' => 'driver',
                'status' => 'completed',
            ]);
        }

        return response()->json($payout->fresh()->toApiArray());
    }

    public function storeEntry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:wallet_deposit,refund,withdrawal'],
            'amount' => ['required', 'numeric'],
            'currency' => ['sometimes', 'string'],
            'paymentMethod' => ['required', 'string'],
            'partyName' => ['required', 'string'],
            'partyRole' => ['required', 'in:driver,passenger,company'],
        ]);

        $transaction = Transaction::create([
            'id' => 'txn_'.now()->getTimestampMs(),
            'reference' => $this->uniqueReference('TXN'),
            'company_id' => $this->tenantId($request) ?? $request->user()->company_id,
            'type' => $data['type'],
            'direction' => $data['type'] === 'wallet_deposit' ? 'credit' : 'debit',
            'amount' => $data['amount'],
            'currency' => $data['currency'] ?? 'ETB',
            'payment_method' => $data['paymentMethod'],
            'party_name' => $data['partyName'],
            'party_role' => $data['partyRole'],
            'status' => 'completed',
        ]);

        return response()->json($transaction->toApiArray(), 201);
    }

    private function uniqueReference(string $prefix): string
    {
        do {
            $reference = $prefix.'-'.random_int(1000, 9999);
        } while (Transaction::where('reference', $reference)->exists());

        return $reference;
    }
}
