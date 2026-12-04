<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Passenger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PassengerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Passenger::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        if ($search = $request->query('search')) {
            $clean = preg_replace('/\s+/', '', $search);
            $query->where(function ($q) use ($search, $clean) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereRaw("REPLACE(phone, ' ', '') LIKE ?", ["%{$clean}%"]);
            });
        }

        return response()->json([
            'data' => $query->get()->map(fn (Passenger $passenger) => $passenger->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'email' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        $passenger = Passenger::create([
            'id' => 'pas_'.Str::lower(Str::random(10)),
            'company_id' => $this->tenantId($request) ?? $request->user()->company_id,
            'name' => $data['name'],
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'status' => 'active',
            'total_rides' => 0,
            'wallet_balance' => 0,
            'rating' => 5.0,
            'complaints_count' => 0,
            'notes' => $data['notes'] ?? '',
        ]);

        return response()->json($passenger->toApiArray(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string'],
            'phone' => ['sometimes', 'string'],
            'email' => ['nullable', 'string'],
            'status' => ['sometimes', 'in:active,suspended'],
            'notes' => ['nullable', 'string'],
        ]);

        $passenger = Passenger::findOrFail($id);
        $passenger->fill($data);
        $passenger->save();

        return response()->json($passenger->fresh()->toApiArray());
    }
}
