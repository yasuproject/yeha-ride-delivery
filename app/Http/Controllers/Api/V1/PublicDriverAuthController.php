<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverUpload;
use App\Rules\EthiopianPhone;
use App\Services\SmsEthiopiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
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
            'driverLicenseImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'libreImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'nationalIdFrontImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'nationalIdBackImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'city' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', 'string', 'min:6'],
            'upload_token' => ['nullable', 'string', 'min:16', 'max:128'],
            'upload_ids' => ['nullable'], // JSON string or array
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
        if (!empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        // Legacy direct multipart uploads (kept for backward compatibility)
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

        $uploadIds = $this->parseUploadIds($data['upload_ids'] ?? null);
        $uploadToken = (string) ($data['upload_token'] ?? '');

        $driver = DB::transaction(function () use ($existing, $payload, $uploadIds, $uploadToken) {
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

            if (!empty($uploadIds)) {
                $this->attachUploadedFiles($driver, $uploadIds, $uploadToken);
                $driver = $driver->fresh();
            }

            return $driver;
        });

        return response()->json([
            'ok' => true,
            'message' => 'Registration submitted. Waiting for admin approval.',
            'driver' => $driver->toApiArray(),
            // Pending drivers still need a token so the app can poll their own
            // verification status without falling back to phone matching.
            'token' => $this->issueToken($driver),
        ], 201);
    }

    private function parseUploadIds(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) return $decoded;
        }
        return [];
    }

    private function attachUploadedFiles(Driver $driver, array $uploadIds, string $uploadToken): void
    {
        if ($uploadToken === '') {
            abort(422, 'upload_token is required when upload_ids are provided.');
        }

        $map = [
            'profileImage' => 'avatar_url',
            'carImage' => 'car_image',
            'driverLicenseImage' => 'driver_license_image',
            'libreImage' => 'libre_image',
            'nationalIdFrontImage' => 'national_id_front_image',
            'nationalIdBackImage' => 'national_id_back_image',
        ];

        $tokenHash = hash('sha256', $uploadToken);
        $updates = [];

        foreach ($map as $category => $column) {
            $id = $uploadIds[$category] ?? null;
            if (!$id) continue;

            $upload = DriverUpload::where('upload_uuid', $id)->lockForUpdate()->first();
            if (!$upload) abort(422, "Uploaded file not found for {$category}.");
            if ($upload->upload_token_hash !== $tokenHash) abort(403, 'Upload token mismatch.');
            if ($upload->category !== $category) abort(422, 'Upload category mismatch.');
            if ($upload->used_at !== null && $upload->used_by_driver_id !== $driver->id) abort(422, 'Upload already used.');
            if ($upload->expires_at && $upload->expires_at->isPast()) abort(422, 'Upload expired. Please upload the file again.');
            if (!Storage::disk($upload->disk)->exists($upload->path)) abort(422, 'Uploaded file is missing. Please upload again.');

            $ext = pathinfo($upload->path, PATHINFO_EXTENSION) ?: 'bin';
            $finalPath = 'drivers/' . $driver->id . '/' . $category . '_' . Str::lower(Str::random(8)) . '.' . $ext;
            $contents = Storage::disk($upload->disk)->get($upload->path);
            Storage::disk('public')->put($finalPath, $contents);

            $updates[$column] = '/storage/' . ltrim($finalPath, '/');
            $upload->used_at = now();
            $upload->used_by_driver_id = $driver->id;
            $upload->save();
        }

        if (!empty($updates)) {
            $driver->fill($updates);
            $driver->save();
        }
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

        if ($purpose === 'first_login') {
            $driver->forceFill(['first_login_verified_at' => now()])->save();
            $driver = $driver->fresh();
        }

        return response()->json([
            'ok' => true,
            'registered' => true,
            'verified' => true,
            'message' => $purpose === 'first_login' ? 'Phone verified. Welcome to Yeha Ride.' : 'Login successful.',
            'token' => $this->issueToken($driver),
            'driver' => $driver->toApiArray(),
        ]);
    }

    public function checkPhone(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate(['phone' => ['required', 'string', new EthiopianPhone]]);
        $driver = Driver::where('phone', $data['phone'])->first();
        return response()->json([
            'ok' => true,
            'registered' => (bool) $driver,
            'hasPassword' => (bool) ($driver?->password),
            'driver' => $driver?->toApiArray(),
        ]);
    }

    public function login(Request $request, SmsEthiopiaService $sms): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'password' => ['required', 'string', 'min:6'],
        ]);
        $driver = Driver::where('phone', $data['phone'])->first();
        if (!$driver) {
            return response()->json(['ok' => false, 'message' => 'Account not found. Please register.'], 404);
        }
        if (!$driver->password || !Hash::check($data['password'], $driver->password)) {
            return response()->json(['ok' => false, 'message' => 'Incorrect password.'], 422);
        }

        // First approved login: require OTP verification before issuing a session.
        if (($driver->verification_status ?? 'pending') === 'approved' && !$driver->first_login_verified_at) {
            $otp = (string) random_int(100000, 999999);
            $key = $this->otpKey($data['phone'], 'first_login');
            Cache::put($key, ['hash' => Hash::make($otp), 'attempts' => 0], now()->addMinutes(5));
            $result = $sms->send($data['phone'], "Yeha Ride code: {$otp}. Valid for 5 minutes.");
            $sent = (bool) ($result['sent'] ?? false);
            $payload = [
                'ok' => true,
                'requiresOtp' => true,
                'purpose' => 'first_login',
                'phone' => $data['phone'],
                'message' => $sent
                    ? 'For your security, enter the verification code sent to your phone.'
                    : 'For your security, verify your phone to complete first login.',
                'sent' => $sent,
                'expiresInSeconds' => 300,
            ];
            if (!$sent && config('app.debug')) {
                $payload['devCode'] = $otp;
            }
            return response()->json($payload);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Login successful.',
            'token' => $this->issueToken($driver),
            'driver' => $driver->toApiArray(),
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'code' => ['required', 'string', 'size:6'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);
        $key = $this->otpKey($data['phone'], 'reset_password');
        $record = Cache::get($key);
        if (!$record || !Hash::check($data['code'], $record['hash'])) {
            return response()->json(['ok' => false, 'message' => 'Invalid or expired OTP code.'], 422);
        }
        $driver = Driver::where('phone', $data['phone'])->first();
        if (!$driver) {
            return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        }
        $driver->password = Hash::make($data['password']);
        $driver->save();
        Cache::forget($key);
        return response()->json(['ok' => true, 'message' => 'Password updated successfully.', 'driver' => $driver->fresh()->toApiArray()]);
    }

    public function profile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver_id' => ['required', 'string'],
            'phone' => ['required', 'string', new EthiopianPhone],
        ]);
        $phone = EthiopianPhone::normalize($data['phone']);
        $driver = $this->authorizeDriver($request, $data['driver_id'], $phone);
        if (!$driver) return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        return response()->json(['ok' => true, 'driver' => $driver->toApiArray()]);
    }

    /**
     * Updates the driver-controlled parts of a profile. Name, phone, email and
     * city are intentionally owned by operations staff, so the app only sends
     * the emergency-contact block (name + phone + relationship).
     */
    public function updateProfile(Request $request): JsonResponse
    {
        if ($request->has('phone')) $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        if ($request->filled('emergencyContactPhone')) $request->merge(['emergencyContactPhone' => EthiopianPhone::normalize((string) $request->input('emergencyContactPhone', ''))]);
        if ($request->has('emergencyContactPhone') && !$request->filled('emergencyContactPhone')) $request->merge(['emergencyContactPhone' => null]);
        $data = $request->validate([
            'driver_id' => ['required', 'string'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'emergencyContactName' => ['nullable', 'string', 'max:120'],
            'emergencyContactPhone' => ['nullable', 'string', new EthiopianPhone],
            'emergencyContactRelation' => ['nullable', 'string', 'max:60'],
        ]);
        $driver = $this->authorizeDriver($request, $data['driver_id'], $data['phone']);
        if (!$driver) return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        $map = [
            'emergencyContactName' => 'emergency_contact_name',
            'emergencyContactPhone' => 'emergency_contact_phone',
            'emergencyContactRelation' => 'emergency_contact_relation',
        ];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $data)) $driver->{$col} = $data[$in] === '' ? null : $data[$in];
        }
        $driver->save();
        return response()->json(['ok' => true, 'message' => 'Profile updated.', 'driver' => $driver->fresh()->toApiArray()]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        if ($request->has('phone')) $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        $data = $request->validate([
            'driver_id' => ['required', 'string'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);
        $driver = $this->authorizeDriver($request, $data['driver_id'], $data['phone']);
        if (!$driver) return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        if (!$driver->password || !Hash::check($data['current_password'], $driver->password)) {
            return response()->json(['ok' => false, 'message' => 'Current password is incorrect.'], 422);
        }
        $driver->password = Hash::make($data['password']);
        $driver->save();
        return response()->json(['ok' => true, 'message' => 'Password changed successfully.']);
    }

    /**
     * Issues a per-driver API token. Only the hash is stored, so a database
     * leak does not expose usable bearer tokens.
     */
    private function issueToken(Driver $driver): string
    {
        $token = Str::random(64);
        $driver->api_token_hash = hash('sha256', $token);
        $driver->save();

        return $token;
    }

    /**
     * Authorizes a driver-scoped request. New sessions send a bearer token; the
     * id + phone pair remains a backward-compatible fallback for older builds.
     */
    private function authorizeDriver(Request $request, string $driverId, string $phone): ?Driver
    {
        $token = $request->bearerToken();
        if ($token !== null && $token !== '') {
            $driver = Driver::where('id', $driverId)->first();
            if (! $driver || ! $driver->api_token_hash) return null;

            return hash_equals($driver->api_token_hash, hash('sha256', $token)) ? $driver : null;
        }

        return Driver::where('id', $driverId)->where('phone', $phone)->first();
    }

    private function otpKey(string $phone, string $purpose): string
    {
        return 'otp:' . $purpose . ':' . preg_replace('/\D+/', '', $phone);
    }
}
