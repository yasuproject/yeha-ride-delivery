<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = NotificationCampaign::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (NotificationCampaign $campaign) => $campaign->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string'],
            'message' => ['required', 'string'],
            'audience' => ['required', 'string'],
            'channel' => ['required', 'string'],
            'recipientCount' => ['sometimes', 'integer'],
        ]);

        $campaign = NotificationCampaign::create([
            'id' => 'not_'.now()->getTimestampMs(),
            'company_id' => $this->tenantId($request) ?? $request->user()->company_id,
            'title' => $data['title'],
            'message' => $data['message'],
            'audience' => $data['audience'],
            'channel' => $data['channel'],
            'recipient_count' => $data['recipientCount'] ?? 0,
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        return response()->json($campaign->toApiArray(), 201);
    }

    public function templates(): JsonResponse
    {
        return response()->json([
            'data' => NotificationTemplate::query()
                ->orderBy('name')
                ->get()
                ->map(fn (NotificationTemplate $template) => $template->toApiArray()),
        ]);
    }
}
