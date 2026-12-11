<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Passenger;
use App\Support\EthiopianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Passenger lookup for the driver app.
 *
 * The driver only sees passengers that belong to their own company (plus any
 * global records), and only the fields needed to confirm who is in the car.
 * Nothing here exposes wallet balances, notes or complaint history.
 */
class DriverPassengerController extends Controller
{
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:30'],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        $phone = trim((string) ($data['phone'] ?? ''));
        $search = trim((string) ($data['search'] ?? ''));

        if ($phone === '' && $search === '') {
            return response()->json(['data' => []]);
        }

        $driver = $request->attributes->get('driver');
        if (! $driver) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $query = Passenger::query()
            ->select(['id', 'company_id', 'name', 'phone', 'avatar_url', 'rating', 'total_rides', 'status'])
            ->orderByDesc('total_rides')
            ->orderBy('name');

        if ($driver->company_id) {
            $companyId = $driver->company_id;
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        if ($phone !== '') {
            $normalized = EthiopianPhone::normalize($phone);
            $digits = preg_replace('/\D+/', '', $phone) ?? '';

            $query->where(function ($q) use ($normalized, $digits) {
                if ($normalized !== null) {
                    $q->where('phone', $normalized);
                }

                if ($digits !== '') {
                    // Match a typed prefix against the stored +251 number so the
                    // driver can auto-fill while still entering the number.
                    $local = strlen($digits) >= 9 ? substr($digits, -9) : $digits;
                    $q->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', '') LIKE ?",
                        ["%{$local}"]
                    );
                }
            });
        } else {
            $clean = preg_replace('/\s+/', '', $search) ?? '';

            $query->where(function ($q) use ($search, $clean) {
                $q->where('name', 'like', "%{$search}%");

                if ($clean !== '') {
                    $q->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', '') LIKE ?",
                        ["%{$clean}%"]
                    );
                }
            });
        }

        $passengers = $query->limit(10)->get();

        return response()->json([
            'data' => $passengers
                ->map(fn (Passenger $passenger) => $this->publicPassenger($passenger))
                ->values(),
        ]);
    }

    /**
     * Saves a passenger the driver typed in the app when the phone number is
     * not in the company database yet. The record is scoped to the driver's
     * company and can be reused instantly by phone or name on later trips.
     */
    public function store(Request $request): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        if (! $driver) {
            return response()->json(['ok' => false, 'message' => 'Authentication required.'], 401);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
        ]);

        $phone = EthiopianPhone::normalize($data['phone']);
        if ($phone === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Enter a valid Ethiopian mobile number.',
                'errors' => ['phone' => ['Enter a valid Ethiopian mobile number.']],
            ], 422);
        }

        $name = trim((string) preg_replace('/\s+/', ' ', $data['name']));
        if ($name === '') {
            return response()->json([
                'ok' => false,
                'message' => 'The passenger name is required.',
                'errors' => ['name' => ['The passenger name is required.']],
            ], 422);
        }

        $companyId = $driver->company_id ?: 'comp_yeha';

        $passenger = $this->findPassenger($phone, $companyId);
        if ($passenger) {
            // The driver may still be typing the name when the first save
            // lands, so keep the most recent spelling instead of returning a
            // half-typed name forever.
            if ($passenger->name !== $name) {
                $passenger->name = $name;
                $passenger->save();
            }

            return response()->json([
                'data' => $this->publicPassenger($passenger),
                'created' => false,
            ]);
        }

        try {
            $passenger = Passenger::create([
                'id' => 'pas_' . Str::lower(Str::random(10)),
                'company_id' => $companyId,
                'name' => $name,
                'phone' => $phone,
                'email' => null,
                'status' => 'active',
                'total_rides' => 0,
                'wallet_balance' => 0,
                'rating' => 5.0,
                'complaints_count' => 0,
                'notes' => '',
            ]);
        } catch (\Throwable) {
            // A concurrent request may have saved the same phone already.
            $passenger = $this->findPassenger($phone, $companyId);
            if (! $passenger) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Could not save the passenger.',
                ], 500);
            }
        }

        return response()->json([
            'data' => $this->publicPassenger($passenger),
            'created' => true,
        ], 201);
    }

    private function findPassenger(string $phone, string $companyId): ?Passenger
    {
        return Passenger::query()
            ->where('phone', $phone)
            ->where(function ($query) use ($companyId) {
                $query->where('company_id', $companyId)->orWhereNull('company_id');
            })
            ->orderByDesc('total_rides')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function publicPassenger(Passenger $passenger): array
    {
        return [
            'id' => $passenger->id,
            'name' => $passenger->name,
            'phone' => $passenger->phone,
            'avatarUrl' => $passenger->avatar_url,
            'rating' => $passenger->rating !== null ? (float) $passenger->rating : null,
            'totalRides' => (int) $passenger->total_rides,
            'status' => $passenger->status,
        ];
    }
}
