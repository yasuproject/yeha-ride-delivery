<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotificationJob;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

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
            'title' => ['required', 'string', 'max:190'],
            'message' => ['required', 'string', 'max:2000'],
            'audience' => ['required', 'string', 'max:50'],
            'channel' => ['required', 'string', 'max:50'],
            'recipientCount' => ['sometimes', 'integer'],
            'test' => ['sometimes', 'boolean'],
        ]);

        $test = (bool) ($data['test'] ?? false);
        $audience = strtolower((string) $data['audience']);
        $companyId = $this->tenantId($request) ?? $request->user()->company_id;

        $driverQuery = Driver::query();
        if ($companyId) $driverQuery->where('company_id', $companyId);
        if ($test) $driverQuery->limit(1);

        $drivers = $driverQuery->get(['id', 'company_id', 'name']);
        $targetDrivers = $this->targetsDrivers($audience);

        $sentTokens = 0;
        $recipientCount = 0;
        if ($targetDrivers) {
            foreach ($drivers as $driver) {
                $recipientCount++;
                DriverNotification::create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $driver->company_id ?: $companyId,
                    'driver_id' => $driver->id,
                    'title' => $data['title'],
                    'body' => $data['message'],
                    'type' => 'info',
                    'category' => 'admin',
                    'data' => ['type' => 'admin_broadcast', 'audience' => $audience, 'screen' => 'notifications'],
                    'read' => false,
                ]);

                $hasToken = DeviceToken::where('owner_type', 'driver')->where('owner_id', $driver->id)->whereNotNull('token')->exists();
                if ($hasToken) {
                    $sentTokens++;
                    $job = new SendPushNotificationJob(
                        'driver',
                        (string) $driver->id,
                        (string) $data['title'],
                        (string) $data['message'],
                        [
                            'type' => 'admin_broadcast',
                            'screen' => 'notifications',
                            'audience' => $audience,
                        ]
                    );
                    // Send synchronously for reliability on cPanel/shared hosting (no queue worker needed).
                    dispatch_sync($job);
                }
            }
        }

        $campaignId = 'not_'.now()->getTimestampMs();
        $campaignPayload = [
            'id' => $campaignId,
            'company_id' => $companyId,
            'title' => $data['title'],
            'message' => $data['message'],
            'audience' => $data['audience'],
            'channel' => $data['channel'],
            'recipient_count' => $recipientCount > 0 ? $recipientCount : (int) ($data['recipientCount'] ?? 0),
            'status' => $test ? 'test_sent' : 'sent',
            'sent_at' => now(),
        ];

        try {
            $campaign = NotificationCampaign::create($campaignPayload);
            $payload = $campaign->toApiArray();
        } catch (\Throwable $e) {
            // Keep broadcast/test-send working even if campaign table is missing on server.
            \Illuminate\Support\Facades\Log::warning('NotificationCampaign create failed', ['error' => $e->getMessage()]);
            $payload = [
                'id' => $campaignId,
                'companyId' => $companyId,
                'title' => $data['title'],
                'message' => $data['message'],
                'audience' => $data['audience'],
                'channel' => $data['channel'],
                'recipientCount' => $recipientCount > 0 ? $recipientCount : (int) ($data['recipientCount'] ?? 0),
                'status' => $test ? 'test_sent' : 'sent',
                'sentAt' => now()->toISOString(),
            ];
        }

        $fcmConfigured = false;
        try { $fcmConfigured = app(\App\Services\FcmService::class)->isConfigured(); } catch (\Throwable $e) {}

        $meta = [
            'targetedDrivers' => $recipientCount,
            'queuedPushJobs' => $sentTokens,
            'fcmConfigured' => $fcmConfigured,
            'test' => $test,
        ];
        $payload['meta'] = $meta;

        return response()->json([
            'data' => $payload,
            'meta' => $meta,
        ], 201);
    }

    public function testSend(Request $request): JsonResponse
    {
        $request->merge(['test' => true]);
        return $this->store($request);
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

    private function targetsDrivers(string $audience): bool
    {
        return in_array($audience, ['all', 'drivers', 'all_drivers', 'all drivers', 'driver'], true);
    }
}
