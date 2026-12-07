<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Rules\EthiopianPhone;
use App\Services\SmsEthiopiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PublicDriverAuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }

        $data = $request->validate([
            'firstName' => ['required', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'email' => ['nullable', 'string', 'email', 'max:150'],
            'profileImage' => ['nullable', 'file', 'image', 'max:5120'],
            'vehicleModel' => ['required', 'string', 'max:150'],
            'vehicleColor' => ['nullable', 'string', 'max:50'],
            'plateNumber' => ['required', 'string', 'max:50'],
            'drivingLicenseNumber' => ['required', 'string', 'max:100'],
            'vehicleType' => ['sometimes', 'string', 'max:50'],
            'serviceTypes' => ['required', 'array', 'min:1'],
            'serviceTypes.*' => ['string', Rule::in(['ride', 'delivery', 'carwash'])],
            'carImage' => ['nullable', 'file', 'image', 'max:5120'],
            'driverLicenseImage' => ['nullable', 'file', 'image', 'max:5120'],
            'libreImage' => ['nullable', 'file', 'image', 'max:5120'],
            'nationalIdFrontImage' => ['nullable', 'file', 'image', 'max:5120'],
            'nationalIdBackImage' => ['nullable', 'file', 'image', 'max:5120'],
            'city' => ['nullable', 'string', 'max:100'],
        ]);

        $existing = Driver::where('phone', $data['phone'])->first();
        $disk = 'public';
        $upload = function (string $key) use ($request, $disk): ?string {
            if (!$request->hasFile($key)) return null;
            $path = $request->file($key)->store('drivers', $disk);
            return '/storage/' . ltrim($path, '/');
        };

        $fullName = trim($data['firstName'] . ' ' . $data['lastName']);
        $payload = [
            'company_id' => $existing?->company_id ?? 'comp_yeha',
            'first_name' => $data['firstName'],
            'last_name' => $data['lastName'],
            'name' => $fullName,
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'vehicle_model' => $data['vehicleModel'],
            'vehicle_color' => $data['vehicleColor'] ?? 'N/A',
            'plate_number' => $data['plateNumber'],
            'driving_license_number' => $data['drivingLicenseNumber'],
            'vehicle_type' => $data['vehicleType'] ?? 'sedan',
            'service_types' => $data['serviceTypes'],
            'verification_status' => 'pending',
            'availability' => 'offline',
            'location' => ['lat' => 13.4967, 'lng' => 39.4753, 'address' => ($data['city'] ?? 'Mekelle')],
            'last_location_at' => now(),
            'joined_at' => $existing?->joined_at ?? now()->toDateString(),
            'documents' => [],
        ];

        foreach ([
            'profileImage' => 'avatar_url',
            'carImage' => 'car_image',
            'driverLicenseImage' => 'driver_license_image',
            'libreImage' => 'libre_image',
            'nationalIdFrontImage' => 'national_id_front_image',
            'nationalIdBackImage' => 'national_id_back_image',
        ] as $input => $column) {
            $uploaded = $upload($input);
            if ($uploaded) $payload[$column] = $uploaded;
        }

        if ($existing) {
            $existing->fill($payload);
            $existing->save();
            $driver = $existing->fresh();
        } else {
            $payload['id'] = 'drv_' . Str::lower(Str::random(10));
            $payload['rating'] = 5.0;
            $payload['total_rides'] = 0;
            $payload['earnings_today'] = 0;
            $payload['wallet_balance'] = 0;
            $payload['complaints_count'] = 0;
            $driver = Driver::create($payload);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Registration submitted. Waiting for admin approval.',
            'driver' => $driver->toApiArray(),
        ], 201);
    }

    public function sendOtp(Request $request, SmsEthiopiaService $sms): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'purpose' => ['nullable', 'string', 'max:30'],
        ]);

        $purpose = $data['purpose'] ?? 'login';
        $otp = (string) random_int(100000, 999999);
        $key = $this->otpKey($data['phone'], $purpose);
        Cache::put($key, [
            'hash' => Hash::make($otp),
            'attempts' => 0,
        ], now()->addMinutes(5));

        $message = "Yeha Ride code: {$otp}. Valid for 5 minutes.";
        $result = $sms->send($data['phone'], $message);
        $sent = (bool) ($result['sent'] ?? false);

        $payload = [
            'ok' => true,
            'message' => $sent ? 'OTP sent.' : 'OTP generated.',
            'sent' => $sent,
            'expiresInSeconds' => 300,
        ];

        // Dev convenience only when SMS is not configured/sent.
        if (!$sent && config('app.debug')) {
            $payload['devCode'] = $otp;
        }

        return response()->json($payload);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'code' => ['required', 'string', 'size:6'],
            'purpose' => ['nullable', 'string', 'max:30'],
        ]);

        $purpose = $data['purpose'] ?? 'login';
        $key = $this->otpKey($data['phone'], $purpose);
        $record = Cache::get($key);
        if (!$record) {
            return response()->json(['ok' => false, 'message' => 'OTP expired. Please request a new code.'], 422);
        }
        if (($record['attempts'] ?? 0) >= 5) {
            Cache::forget($key);
            return response()->json(['ok' => false, 'message' => 'Too many attempts. Request a new code.'], 429);
        }
        if (!Hash::check($data['code'], $record['hash'])) {
            $record['attempts'] = ($record['attempts'] ?? 0) + 1;
            Cache::put($key, $record, now()->addMinutes(5));
            return response()->json(['ok' => false, 'message' => 'Invalid OTP code.'], 422);
        }

        Cache::forget($key);

        $driver = Driver::where('phone', $data['phone'])->first();
        if (!$driver) {
            return response()->json([
                'ok' => true,
                'registered' => false,
                'message' => 'Phone verified. Please complete registration.',
                'driver' => null,
            ]);
        }

        return response()->json([
            'ok' => true,
            'registered' => true,
            'message' => 'Login successful.',
            'driver' => $driver->toApiArray(),
        ]);
    }

    private function otpKey(string $phone, string $purpose): string
    {
        return 'otp:' . $purpose . ':' . preg_replace('/\D+/', '', $phone);
    }
}
