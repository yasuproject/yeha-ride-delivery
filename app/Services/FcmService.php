<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class FcmService
{
    /** @param array<string,string> $data */
    public function sendToOwner(string $ownerType, string $ownerId, string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('owner_type', $ownerType)->where('owner_id', $ownerId)->pluck('token')->filter()->unique()->values();
        Log::info('FCM sendToOwner', ['ownerType' => $ownerType, 'ownerId' => $ownerId, 'tokens' => $tokens->count(), 'title' => $title]);
        foreach ($tokens as $token) {
            $this->sendToToken((string) $token, $title, $body, $data);
        }
    }

    /** @param array<string,string> $data */
    public function sendToAdmins(string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('owner_type', 'admin')->pluck('token')->filter()->unique()->values();
        Log::info('FCM sendToAdmins', ['tokens' => $tokens->count(), 'title' => $title]);
        foreach ($tokens as $token) {
            $this->sendToToken((string) $token, $title, $body, $data);
        }
    }

    /** @param array<string,string> $data @return array{ok:bool,skipped?:bool,error?:string} */
    public function sendToToken(string $token, string $title, string $body, array $data = []): array
    {
        $cfg = $this->config();
        $projectId = (string) ($cfg['projectId'] ?? '');
        $serviceAccountJson = (string) ($cfg['serviceAccountJson'] ?? '');
        $serviceAccountPath = (string) ($cfg['serviceAccountPath'] ?? '');
        $serverKey = (string) ($cfg['serverKey'] ?? '');
        $enabled = (bool) ($cfg['enabled'] ?? true);

        if (!$enabled) {
            Log::info('FCM skipped: disabled in settings.', ['title' => $title]);
            return ['ok' => false, 'skipped' => true, 'error' => 'disabled'];
        }

        // Prefer HTTP v1 when service account is configured.
        if ($serviceAccountJson !== '' || $serviceAccountPath !== '') {
            return $this->sendV1($token, $title, $body, $data, $serviceAccountPath, $projectId, $serviceAccountJson);
        }

        if ($serverKey === '') {
            Log::warning('FCM skipped: set FCM_SERVER_KEY or FIREBASE_CREDENTIALS/service account JSON in dashboard settings.', ['title' => $title]);
            return ['ok' => false, 'skipped' => true, 'error' => 'missing_fcm_credentials'];
        }

        return $this->sendLegacy($token, $title, $body, $data, $serverKey);
    }

    /** @return array<string,mixed> */
    public function isConfigured(): bool
    {
        $cfg = $this->config();
        if (!($cfg['enabled'] ?? true)) return false;
        $json = trim((string) ($cfg['serviceAccountJson'] ?? ''));
        $path = trim((string) ($cfg['serviceAccountPath'] ?? ''));
        $serverKey = trim((string) ($cfg['serverKey'] ?? ''));
        if ($json !== '' || $serverKey !== '') return true;
        if ($path === '') return false;
        if (is_file($path)) return true;
        return is_file(base_path($path));
    }

    private function config(): array
    {
        $cfg = [
            'enabled' => true,
            'projectId' => (string) (env('FCM_PROJECT_ID', '') ?: env('FIREBASE_PROJECT_ID', '')),
            'serviceAccountPath' => (string) (env('FIREBASE_CREDENTIALS', '') ?: env('FCM_SERVICE_ACCOUNT', '') ?: env('GOOGLE_APPLICATION_CREDENTIALS', '')),
            'serviceAccountJson' => '',
            'serverKey' => (string) env('FCM_SERVER_KEY', ''),
        ];
        try {
            if (Schema::hasTable('system_settings')) {
                $db = SystemSetting::getValue('fcm', []);
                if (is_array($db)) {
                    if (array_key_exists('enabled', $db)) $cfg['enabled'] = (bool) $db['enabled'];
                    if (!empty($db['projectId'])) $cfg['projectId'] = (string) $db['projectId'];
                    if (!empty($db['serverKey'])) $cfg['serverKey'] = (string) $db['serverKey'];
                    if (!empty($db['serviceAccountJson'])) $cfg['serviceAccountJson'] = (string) $db['serviceAccountJson'];
                }
            }
        } catch (\Throwable $e) {
            // ignore DB config read failures
        }
        return $cfg;
    }

    /** @param array<string,string> $data @return array{ok:bool,skipped?:bool,error?:string} */
    private function sendLegacy(string $token, string $title, string $body, array $data, string $serverKey): array
    {
        try {
            $channel = $this->channelFor($data);
            $sound = $this->soundFor($data);
            // Trip requests are data-only: a `notification` block would be
            // displayed by the system directly when the app is killed, and
            // the app's background handler (which posts the full-screen
            // calling alert) would never run. Data-only high-priority
            // messages wake that handler instead.
            $isTripRequest = (($data['type'] ?? '') === 'trip_requested');
            $payload = [
                'to' => $token,
                'priority' => 'high',
                'android_channel_id' => $channel,
                'data' => $this->stringifyData($data + ['title' => $title, 'body' => $body, 'click_action' => 'FLUTTER_NOTIFICATION_CLICK']),
            ];
            if (!$isTripRequest) {
                $payload['notification'] = [
                    'title' => $title,
                    'body' => $body,
                    'sound' => $sound,
                    'icon' => 'ic_stat_yeha',
                    'color' => '#059669',
                    'tag' => $this->notificationTag($data),
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                ];
            }
            $res = Http::withToken($serverKey)
                ->acceptJson()
                ->asJson()
                ->post('https://fcm.googleapis.com/fcm/send', $payload);
            if ($res->failed()) {
                Log::warning('FCM legacy send failed', ['status' => $res->status(), 'body' => $res->body()]);
                return ['ok' => false, 'error' => 'legacy_http_' . $res->status()];
            }
            Log::info('FCM legacy send ok', ['status' => $res->status(), 'body' => $res->json()]);
            return ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('FCM legacy send exception', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** @param array<string,string> $data @return array{ok:bool,skipped?:bool,error?:string} */
    private function sendV1(string $token, string $title, string $body, array $data, string $serviceAccountPath, string $projectId = '', string $serviceAccountJson = ''): array
    {
        try {
            $sa = null;
            if ($serviceAccountJson !== '') {
                $sa = json_decode($serviceAccountJson, true);
            } else {
                $path = $serviceAccountPath;
                if (!is_file($path)) {
                    // allow relative to base_path/storage
                    $candidate = base_path($path);
                    if (is_file($candidate)) $path = $candidate;
                }
                if (!is_file($path)) {
                    Log::warning('FCM v1 skipped: service account file not found', ['path' => $serviceAccountPath]);
                    return ['ok' => false, 'skipped' => true, 'error' => 'service_account_file_not_found'];
                }
                $sa = json_decode((string) file_get_contents($path), true);
            }
            if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) {
                Log::warning('FCM v1 skipped: invalid service account json');
                return ['ok' => false, 'skipped' => true, 'error' => 'invalid_service_account'];
            }
            $projectId = $projectId ?: (string) ($sa['project_id'] ?? '');
            if ($projectId === '') {
                Log::warning('FCM v1 skipped: missing project id');
                return ['ok' => false, 'skipped' => true, 'error' => 'missing_project_id'];
            }
            $accessToken = $this->getAccessToken($sa);
            if ($accessToken === null) return ['ok' => false, 'error' => 'access_token_failed'];

            $channel = $this->channelFor($data);
            $sound = $this->soundFor($data);
            // Trip requests are data-only on Android: a `notification` block
            // would be displayed by the system directly when the app is
            // killed and the app's background handler would never run.
            // Data-only high-priority messages wake that handler, which posts
            // the full-screen "incoming call" alert with Accept/Reject.
            $isTripRequest = (($data['type'] ?? '') === 'trip_requested');
            $message = [
                'token' => $token,
                'data' => $this->stringifyData($data + ['title' => $title, 'body' => $body, 'click_action' => 'FLUTTER_NOTIFICATION_CLICK']),
                // Keep trip requests strictly data-only on Android. The Android
                // background handler creates the local alert with its actions.
                // Including android.notification here can make FCM treat the
                // message as a display notification and skip that Dart handler.
                'android' => [
                    'priority' => 'HIGH',
                    'ttl' => $isTripRequest ? '180s' : '3600s',
                ],
            ];
            if (!$isTripRequest) {
                $message['android']['notification'] = [
                    'sound' => $sound,
                    'channel_id' => $channel,
                    'icon' => 'ic_stat_yeha',
                    'color' => '#059669',
                    'tag' => $this->notificationTag($data),
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                    'visibility' => 'PUBLIC',
                    'notification_priority' => 'PRIORITY_MAX',
                    'default_vibrate_timings' => false,
                    'vibrate_timings' => ['0.16s', '0.09s', '0.16s'],
                ];
                // Notification payload: Android/iOS system displays this even
                // when the Flutter app is backgrounded or terminated.
                $message['notification'] = [
                    'title' => $title,
                    'body' => $body,
                ];
            }
            $payload = [
                'message' => array_merge($message, [
                    'apns' => [
                        'headers' => [
                            'apns-priority' => '10',
                            'apns-push-type' => 'alert',
                        ],
                        'payload' => [
                            'aps' => [
                                'alert' => [
                                    'title' => $title,
                                    'body' => $body,
                                ],
                                'sound' => $sound === 'default' ? 'default' : $sound . '.wav',
                                'badge' => 1,
                                'mutable-content' => 1,
                                'category' => $this->notificationTag($data),
                            ],
                        ],
                    ],
                ]), // apns is merged in after `token`/`data`/`android` above
            ];

            $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
            $res = Http::withToken($accessToken)->acceptJson()->asJson()->post($url, $payload);
            if ($res->failed()) {
                Log::warning('FCM v1 send failed', ['status' => $res->status(), 'body' => $res->body()]);
                // If token is unregistered, remove it.
                $bodyJson = $res->json();
                $err = is_array($bodyJson) ? (($bodyJson['error']['details'][0]['errorCode'] ?? $bodyJson['error']['status'] ?? null)) : null;
                // INVALID_ARGUMENT can describe a malformed message payload,
                // not just a bad device token. Only UNREGISTERED proves that
                // this registration token is no longer valid.
                if ($err === 'UNREGISTERED') {
                    DeviceToken::where('token', $token)->delete();
                }
                return ['ok' => false, 'error' => is_string($err) ? $err : ('http_' . $res->status())];
            }
            Log::info('FCM v1 send ok', ['status' => $res->status()]);
            return ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('FCM v1 send exception', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** @param array<string,mixed> $sa */
    private function getAccessToken(array $sa): ?string
    {
        // Google rejects JWTs whose iat/exp are outside its own clock window.
        // Use the Date header from Google's token endpoint as the signing time
        // so notifications still work when this server's clock is skewed.
        $now = $this->googleTime();
        $header = $this->b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $this->b64url(json_encode([
            'iss' => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $input = $header . '.' . $claim;
        $key = openssl_pkey_get_private((string) $sa['private_key']);
        if ($key === false) {
            Log::warning('FCM v1: cannot read private key');
            return null;
        }
        $sig = '';
        $ok = openssl_sign($input, $sig, $key, 'SHA256');
        if (!$ok) {
            Log::warning('FCM v1: cannot sign jwt');
            return null;
        }
        $jwt = $input . '.' . $this->b64url($sig);

        $res = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);
        if ($res->failed()) {
            Log::warning('FCM v1 token exchange failed', ['status' => $res->status(), 'body' => $res->body()]);
            return null;
        }
        $token = $res->json('access_token');
        return is_string($token) && $token !== '' ? $token : null;
    }

    /** @param array<string,mixed> $data */
    private function channelFor(array $data): string
    {
        $type = (string) ($data['type'] ?? '');
        if (in_array($type, ['wallet_recharge', 'wallet_deposit_approved', 'wallet_deposit_rejected'], true)) {
            return 'yeha_wallet_approvals_v3';
        }
        if ($type === 'trip_requested') {
            // Dedicated high-importance channel so trip alerts interrupt when
            // the app is backgrounded/killed, like ride-hailing offers.
            return 'yeha_trip_requests_v1';
        }
        // v2: new channel with explicit sound so existing installs get a proper alerting channel.
        return 'yeha_notifications_v2';
    }

    /** @param array<string,mixed> $data */
    private function soundFor(array $data): string
    {
        $type = (string) ($data['type'] ?? '');
        $approvedWallet = $type === 'wallet_deposit_approved'
            || ($type === 'wallet_recharge' && ($data['status'] ?? '') === 'APPROVED');
        // Use bundled notification sound for wallet approvals and admin broadcasts so
        // background/terminated messages alert like normal messaging apps.
        if ($approvedWallet || $type === 'admin_broadcast' || $type === '') {
            return 'notification';
        }
        if ($type === 'trip_requested') {
            return 'default';
        }
        return 'default';
    }

    /** @param array<string,mixed> $data */
    private function notificationTag(array $data): string
    {
        $type = (string) ($data['type'] ?? '');
        if (in_array($type, ['wallet_recharge', 'wallet_deposit_approved', 'wallet_deposit_rejected'], true)) {
            return 'wallet_recharge';
        }
        if ($type === 'admin_broadcast') return 'admin_broadcast';
        if ($type === 'trip_requested') return 'trip_request';
        return 'yeha_update';
    }

    private function googleTime(): int
    {
        try {
            $res = Http::timeout(5)->head('https://oauth2.googleapis.com/token');
            $date = $res->header('Date');
            if (is_string($date) && $date !== '') {
                $timestamp = strtotime($date);
                if ($timestamp !== false) return $timestamp;
            }
        } catch (\Throwable $e) {
            Log::warning('FCM v1 could not read Google time', ['error' => $e->getMessage()]);
        }
        return time();
    }

    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string>
     */
    private function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if ($v === null) continue;
            $out[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v);
        }
        return $out;
    }
}
