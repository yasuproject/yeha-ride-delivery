<?php

namespace App\Services;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcmService
{
    /** @param array<string,string> $data */
    public function sendToOwner(string $ownerType, string $ownerId, string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('owner_type', $ownerType)->where('owner_id', $ownerId)->pluck('token')->filter()->values();
        foreach ($tokens as $token) {
            $this->sendToToken($token, $title, $body, $data);
        }
    }

    /** @param array<string,string> $data */
    public function sendToAdmins(string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('owner_type', 'admin')->pluck('token')->filter()->values();
        foreach ($tokens as $token) {
            $this->sendToToken($token, $title, $body, $data);
        }
    }

    /** @param array<string,string> $data */
    public function sendToToken(string $token, string $title, string $body, array $data = []): void
    {
        $serverKey = (string) env('FCM_SERVER_KEY', '');
        if ($serverKey === '') {
            // No FCM key configured; skip silently.
            Log::info('FCM skipped (FCM_SERVER_KEY missing).', ['title' => $title]);
            return;
        }

        try {
            $payload = [
                'to' => $token,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $data,
                'priority' => 'high',
            ];
            $res = Http::withToken($serverKey)
                ->acceptJson()
                ->post('https://fcm.googleapis.com/fcm/send', $payload);
            if ($res->failed()) {
                Log::warning('FCM send failed', ['status' => $res->status(), 'body' => $res->body()]);
            }
        } catch (\Throwable $e) {
            Log::warning('FCM send exception', ['error' => $e->getMessage()]);
        }
    }
}
