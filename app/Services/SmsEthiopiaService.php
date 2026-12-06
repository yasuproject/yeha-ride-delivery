<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsEthiopiaService
{
    public function send(string $phone, string $text): array
    {
        $apiKey = (string) config('sms.ethiopia.api_key', '');
        $baseUrl = rtrim((string) config('sms.ethiopia.base_url', 'https://smsethiopia.com'), '/');
        $sendPath = (string) config('sms.ethiopia.send_path', '/api/v2/sms/send');

        if ($apiKey === '') {
            return ['sent' => false, 'skipped' => true, 'reason' => 'SMS_ETHIOPIA_API_KEY not configured'];
        }

        $msisdn = preg_replace('/\D+/', '', $phone);
        if (str_starts_with((string) $msisdn, '0')) {
            $msisdn = '251' . substr((string) $msisdn, 1);
        }
        if (str_starts_with((string) $msisdn, '251') === false && strlen((string) $msisdn) === 9) {
            $msisdn = '251' . $msisdn;
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'KEY' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($baseUrl . $sendPath, [
                    'msisdn' => $msisdn,
                    'text' => $text,
                ]);

            $json = $response->json();
            if (!$response->successful()) {
                Log::warning('SMS Ethiopia send failed', ['status' => $response->status(), 'body' => $json, 'phone' => $msisdn]);
                return ['sent' => false, 'status' => $response->status(), 'response' => $json];
            }

            return ['sent' => (bool) ($json['sent'] ?? true), 'response' => $json];
        } catch (\Throwable $e) {
            Log::warning('SMS Ethiopia send exception', ['message' => $e->getMessage(), 'phone' => $msisdn]);
            return ['sent' => false, 'error' => $e->getMessage()];
        }
    }
}

