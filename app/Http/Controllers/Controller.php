<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Resolve the active tenant (company) for the current request.
     * Super admins may target a tenant via the X-Tenant-ID header; all other
     * users are always scoped to their own company.
     */
    protected function tenantId(Request $request): ?string
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user) {
            return null;
        }

        if ($user->role === 'super_admin') {
            return $request->header('X-Tenant-ID') ?: $user->company_id;
        }

        return $user->company_id;
    }

    protected function isSuperAdmin(Request $request): bool
    {
        return $request->user()?->role === 'super_admin';
    }
}
