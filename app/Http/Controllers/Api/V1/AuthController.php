<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
            'rememberMe' => ['sometimes', 'boolean'],
            'companySlug' => ['nullable', 'string'],
        ]);

        $identifier = trim($data['identifier']);
        $compact = preg_replace('/\s+/', '', $identifier);

        $query = User::query()->where(function ($query) use ($identifier, $compact) {
            $query->where('email', $identifier)
                ->orWhere('phone', $identifier)
                ->orWhere('phone', $compact);
        });

        if (! empty($data['companySlug'])) {
            $companyId = Company::where('slug', $data['companySlug'])->value('id');
            if ($companyId) {
                $query->where('company_id', $companyId);
            }
        }

        $user = $query->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'identifier' => ['invalid_credentials'],
            ])->status(401);
        }

        if ($user->status === 'locked') {
            return response()->json(['message' => 'account_locked'], 403);
        }

        if ($user->status === 'inactive') {
            return response()->json(['message' => 'account_inactive'], 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        // Unique token per login session/user so different users/roles do not share tokens.
        $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis') . Str::lower(Str::random(6)));
        $token = $user->createToken($tokenName, [$user->role ?? 'user'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->fresh()->toApiArray(),
        ]);
    }

    public function demoRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', 'string'],
        ]);

        $user = User::where('role', $data['role'])->where('status', 'active')->first();

        if (! $user) {
            return response()->json(['message' => 'demo_role_unavailable'], 404);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        // Unique token per login session/user so different users/roles do not share tokens.
        $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis') . Str::lower(Str::random(6)));
        $token = $user->createToken($tokenName, [$user->role ?? 'user'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->fresh()->toApiArray(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->user()->toApiArray());
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['message' => 'logged_out']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['identifier' => ['required', 'string']]);

        return response()->json(['message' => 'reset_link_sent']);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $request->validate(['phone' => ['required', 'string']]);

        return response()->json(['message' => 'otp_sent']);
    }
}
