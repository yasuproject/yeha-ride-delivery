<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CompanyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Company::query()->orderBy('created_at');

        if (! $this->isSuperAdmin($request)) {
            $query->where('id', $request->user()->company_id);
        }

        $companies = $query->get()->map(fn (Company $company) => $company->toApiArray());

        return response()->json(['data' => $companies]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        if (! $this->isSuperAdmin($request) && $company->id !== $request->user()->company_id) {
            abort(404);
        }

        return response()->json($company->toApiArray());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string'],
            'status' => ['sometimes', 'string'],
            'subscriptionPlan' => ['sometimes', 'string'],
            'subscriptionExpiresAt' => ['nullable', 'string'],
            'branding' => ['required', 'array'],
            'modules' => ['required', 'array'],
            'fareConfig' => ['required', 'array'],
        ]);

        $company = Company::create([
            'id' => 'comp_'.Str::lower(Str::random(10)),
            'slug' => $data['slug'],
            'status' => $data['status'] ?? 'pending',
            'subscription_plan' => $data['subscriptionPlan'] ?? 'starter',
            'subscription_expires_at' => $data['subscriptionExpiresAt'] ?? null,
            'branding' => $data['branding'],
            'modules' => $data['modules'],
            'fare_config' => $data['fareConfig'],
            'stats' => [
                'totalDrivers' => 0,
                'onlineDrivers' => 0,
                'totalPassengers' => 0,
                'totalRides' => 0,
                'monthlyRevenue' => 0,
            ],
        ]);

        return response()->json($company->toApiArray(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        $data = $request->validate([
            'slug' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'subscriptionPlan' => ['sometimes', 'string'],
            'subscriptionExpiresAt' => ['nullable', 'string'],
            'branding' => ['sometimes', 'array'],
            'modules' => ['sometimes', 'array'],
            'fareConfig' => ['sometimes', 'array'],
            'stats' => ['sometimes', 'array'],
        ]);

        if (isset($data['branding'])) {
            $company->branding = array_merge($company->branding ?? [], $data['branding']);
        }
        if (isset($data['modules'])) {
            $company->modules = array_merge($company->modules ?? [], $data['modules']);
        }
        if (isset($data['fareConfig'])) {
            $company->fare_config = array_merge($company->fare_config ?? [], $data['fareConfig']);
        }
        if (isset($data['stats'])) {
            $company->stats = array_merge($company->stats ?? [], $data['stats']);
        }

        foreach (['slug' => 'slug', 'status' => 'status', 'subscriptionPlan' => 'subscription_plan', 'subscriptionExpiresAt' => 'subscription_expires_at'] as $input => $column) {
            if (array_key_exists($input, $data)) {
                $company->{$column} = $data[$input];
            }
        }

        $company->save();

        return response()->json($company->fresh()->toApiArray());
    }

    public function uploadLogo(Request $request, string $id): JsonResponse
    {
        $company = Company::findOrFail($id);
        if (! $this->isSuperAdmin($request) && $company->id !== $request->user()?->company_id) {
            abort(404);
        }

        $request->validate([
            'logo' => ['required', 'file', 'image', 'max:2048'],
        ]);

        $file = $request->file('logo');
        $path = $file->store('company-logos', 'public');
        $url = Storage::url($path);
        // Make it absolute URL if needed
        if (!str_starts_with($url, 'http')) {
            $url = url($url);
        }

        $branding = $company->branding ?? [];
        $branding['logoUrl'] = $url;
        $company->branding = $branding;
        $company->save();

        return response()->json($company->fresh()->toApiArray());
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended,pending'],
        ]);

        $company = Company::findOrFail($id);
        $company->status = $data['status'];
        $company->save();

        return response()->json($company->fresh()->toApiArray());
    }
}
