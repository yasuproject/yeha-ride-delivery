<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function roles(): JsonResponse
    {
        return response()->json([
            'data' => Role::query()->get()->map(fn (Role $role) => $role->toApiArray()),
        ]);
    }

    public function togglePermission(Request $request, string $roleKey): JsonResponse
    {
        $data = $request->validate([
            'module' => ['required', 'string'],
            'action' => ['required', 'string'],
        ]);

        $role = Role::findOrFail($roleKey);
        $permissions = $role->permissions ?? [];
        $current = $permissions[$data['module']] ?? [];

        if (in_array($data['action'], $current, true)) {
            $current = array_values(array_filter($current, fn ($a) => $a !== $data['action']));
        } else {
            $current[] = $data['action'];
        }

        $permissions[$data['module']] = $current;
        $role->permissions = $permissions;
        $role->save();

        return response()->json($role->fresh()->toApiArray());
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::query()->orderByDesc('created_at');

        if (! $this->isSuperAdmin($request)) {
            $tenantId = $this->tenantId($request);
            if ($tenantId) {
                $query->where('company_id', $tenantId);
            }
        }

        return response()->json([
            'data' => $query->get()->map(fn (AuditLog $log) => $log->toApiArray()),
        ]);
    }
}
