<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\PushNotificationLog;
use App\Services\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 30;

    /** @param array<string,mixed> $data */
    public function __construct(
        public string $ownerType,
        public string $ownerId,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public function handle(FcmService $fcm): void
    {
        $tokens = DeviceToken::where('owner_type', $this->ownerType)
            ->where('owner_id', $this->ownerId)
            ->get(['id', 'token']);

        foreach ($tokens as $tokenRow) {
            $token = (string) ($tokenRow->token ?? '');
            if ($token === '') continue;
            $log = null;
            try {
                $log = PushNotificationLog::create([
                    'id' => (string) Str::uuid(),
                    'owner_type' => $this->ownerType,
                    'owner_id' => $this->ownerId,
                    'device_token_id' => (string) ($tokenRow->id ?? ''),
                    'token_hash' => hash('sha256', $token),
                    'type' => (string) ($this->data['type'] ?? ''),
                    'title' => $this->title,
                    'body' => $this->body,
                    'data' => $this->data,
                    'status' => 'pending',
                    'provider' => 'fcm_v1',
                ]);
            } catch (\Throwable $e) {
                // Logging table may be missing on an unmigrated server; still attempt delivery.
                \Illuminate\Support\Facades\Log::warning('PushNotificationLog create failed', ['error' => $e->getMessage()]);
            }

            try {
                $result = $fcm->sendToToken($token, $this->title, $this->body, $this->data);
                if ($log) {
                    $log->status = $result['ok'] ? 'sent' : (($result['skipped'] ?? false) ? 'skipped' : 'failed');
                    $log->error = $result['error'] ?? null;
                    $log->sent_at = $result['ok'] ? now() : null;
                    $log->save();
                }
            } catch (\Throwable $e) {
                if ($log) {
                    $log->status = 'failed';
                    $log->error = $e->getMessage();
                    $log->save();
                }
                \Illuminate\Support\Facades\Log::warning('FCM job send failed', [
                    'owner_type' => $this->ownerType,
                    'owner_id' => $this->ownerId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
