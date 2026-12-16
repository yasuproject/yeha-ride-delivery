<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->orderBy('name');
        $tenantId = $this->tenantId($request);
        if ($tenantId) {
            $query->where('company_id', $tenantId);
        }
        return response()->json([
            'data' => $query->get()->map(fn (User $u) => $u->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['required', 'string', Rule::exists('roles', 'key')],
            'password' => ['required', 'string', 'min:6'],
            'status' => ['nullable', 'in:active,suspended'],
        ]);

        $tenantId = $this->tenantId($request);
        if (!$tenantId && $request->user()) {
            $tenantId = $request->user()->company_id;
        }
        if (!$tenantId) {
            $tenantId = 'comp_yeha';
        }

        $user = User::create([
            'id' => 'usr_' . Str::lower(Str::random(10)),
            'company_id' => $tenantId,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'status' => $data['status'] ?? 'active',
            'password' => $data['password'],
        ]);

        return response()->json($user->toApiArray(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $tenantId = $this->tenantId($request);
        if ($tenantId && $user->company_id !== $tenantId) {
            abort(404);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['sometimes', 'string', Rule::exists('roles', 'key')],
            'password' => ['nullable', 'string', 'min:6'],
            'status' => ['sometimes', 'in:active,suspended'],
        ]);

        if (isset($data['name'])) {
            $user->name = $data['name'];
        }
        if (isset($data['email'])) {
            $user->email = $data['email'];
        }
        if (array_key_exists('phone', $data)) {
            $user->phone = $data['phone'];
        }
        if (isset($data['role'])) {
            $user->role = $data['role'];
        }
        if (isset($data['status'])) {
            $user->status = $data['status'];
        }
        if (!empty($data['password'])) {
            $user->password = $data['password'];
        }

        $user->save();

        return response()->json($user->fresh()->toApiArray());
    }
}
