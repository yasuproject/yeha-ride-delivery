<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AblyService
{
    private function settings(): array
    {
        try {
            $s = \App\Models\SystemSetting::getValue('ably', []);
            return is_array($s) ? $s : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function configuredKey(): string
    {
        $s = $this->settings();
        $key = trim((string) ($s['serverKey'] ?? ''));
        if ($key !== '') return $key;
        return trim((string) config('services.ably.key'));
    }

    public function enabled(): bool
    {
        return $this->configuredKey() !== '';
    }

    public function isConfigured(): bool
    {
        return $this->enabled();
    }

    public function tokenRequest(string $clientId, ?array $capability = null): array
    {
        $key = $this->configuredKey();
        if (!str_contains($key, ':')) {
            throw new \RuntimeException('Ably key is not configured.');
        }

        [$keyName, $secret] = explode(':', $key, 2);
        $ttl = max(60, (int) config('services.ably.token_ttl_seconds', 3600)) * 1000;
        $timestamp = (int) (now()->valueOf());
        $nonce = Str::random(16);
        $capabilityJson = json_encode($capability ?? $this->defaultCapability(), JSON_UNESCAPED_SLASHES);
        $clientId = trim($clientId);

        $signText = implode("\n", [$keyName, $ttl, $capabilityJson, $clientId, $timestamp, $nonce, '']);
        $mac = base64_encode(hash_hmac('sha256', $signText, $secret, true));

        return [
            'keyName' => $keyName,
            'ttl' => $ttl,
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'capability' => $capabilityJson,
            'clientId' => $clientId,
            'mac' => $mac,
        ];
    }

    public function defaultCapability(): array
    {
        $prefix = $this->prefix();
        return [
            $prefix . ':drivers' => ['subscribe', 'publish', 'presence'],
            $prefix . ':dispatch' => ['subscribe'],
            $prefix . ':driver:*' => ['subscribe', 'publish', 'presence'],
        ];
    }

    public function prefix(): string
    {
        $prefix = trim((string) config('services.ably.channel_prefix', 'yeha'));
        return $prefix !== '' ? $prefix : 'yeha';
    }

    public function publish(string $channel, string $name, array $data): bool
    {
        $key = $this->configuredKey();
        if ($key === '' || !str_contains($key, ':')) {
            return false;
        }

        [$keyName, $secret] = explode(':', $key, 2);
        $response = Http::withBasicAuth($keyName, $secret)
            ->timeout(8)
            ->acceptJson()
            ->post('https://rest.ably.io/channels/' . rawurlencode($channel) . '/messages', [
                'name' => $name,
                'data' => $data,
            ]);

        return $response->successful();
    }

    public function configForClient(): array
    {
        $key = $this->configuredKey();
        $keyName = str_contains($key, ':') ? strstr($key, ':', true) : null;

        return [
            'enabled' => $this->enabled(),
            'keyName' => $keyName,
            'environment' => config('services.ably.environment', 'production'),
            'channelPrefix' => $this->prefix(),
            'channels' => [
                'drivers' => $this->prefix() . ':drivers',
                'dispatch' => $this->prefix() . ':dispatch',
            ],
            'tokenTtlSeconds' => (int) config('services.ably.token_ttl_seconds', 3600),
            'heartbeatIntervalSeconds' => (int) config('services.ably.heartbeat_interval_seconds', 30),
            'staleTimeoutSeconds' => (int) config('services.ably.stale_timeout_seconds', 180),
            'dispatch' => [
                'radiusKm' => (float) config('dispatch.radius_km', 8),
                'offerTimeoutSeconds' => (int) config('dispatch.offer_timeout_seconds', 25),
                'maxAttempts' => (int) config('dispatch.max_attempts', 5),
            ],
        ];
    }
}