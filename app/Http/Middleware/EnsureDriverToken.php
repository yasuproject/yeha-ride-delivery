<?php

namespace App\Http\Middleware;

use App\Models\Driver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the per-driver bearer token issued by the public driver login.
 * Only the SHA-256 hash is stored, so the database never holds usable tokens.
 */
class EnsureDriverToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        $driver = Driver::where('api_token_hash', hash('sha256', $token))->first();

        if (! $driver) {
            return response()->json([
                'ok' => false,
                'message' => 'Session expired. Please login again.',
            ], 401);
        }

        $request->attributes->set('driver', $driver);

        return $next($request);
    }
}
