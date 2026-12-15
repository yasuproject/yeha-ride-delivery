<?php

namespace App\Http\Middleware;

use App\Models\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDispatchPermission
{
    public function handle(Request $request, Closure $next, string $action = 'view'): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'ok' => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        $roleKey = strtolower((string) $user->role);
        if (in_array($roleKey, ['super_admin', 'admin', 'company_admin', 'company_owner'], true)) {
            return $next($request);
        }

        $role = Role::find($roleKey);
        $permissions = is_array($role?->permissions) ? $role->permissions : [];
        $dispatchPermissions = $permissions['dispatch'] ?? [];

        if (! is_array($dispatchPermissions) || ! $this->allows($dispatchPermissions, $action)) {
            return response()->json([
                'ok' => false,
                'message' => 'Dispatch permission required.',
            ], 403);
        }

        return $next($request);
    }

    private function allows(array $permissions, string $action): bool
    {
        return in_array($action, $permissions, true)
            || in_array('manage', $permissions, true)
            || in_array('manage_settings', $permissions, true);
    }
}
