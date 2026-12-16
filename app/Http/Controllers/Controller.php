<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Single-company mode: always scope to the one company in this project.
     */
    protected function tenantId(Request $request): ?string
    {
        // Always use the single company; ignore multi-tenant headers/user company switching.
        return 'comp_yeha';
    }

    protected function isSuperAdmin(Request $request): bool
    {
        return $request->user()?->role === 'super_admin';
    }
}
