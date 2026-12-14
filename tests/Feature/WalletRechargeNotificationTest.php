<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\WalletRechargeRequest;
use App\Services\FcmService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletRechargeNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_a_pending_recharge_notifies_the_driver_and_sends_fcm(): void
    {
        $fcm = new class extends FcmService
        {
            /** @var array<int,array<string,mixed>> */
            public array $ownerCalls = [];

            /** @param array<string,string> $data */
            public function sendToOwner(string $ownerType, string $ownerId, string $title, string $body, array $data = []): void
            {
                $this->ownerCalls[] = [
                    'ownerType' => $ownerType,
                    'ownerId' => $ownerId,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data,
                ];
            }
        };
        $this->app->instance(FcmService::class, $fcm);

        $driver = Driver::create([
            'id' => 'drv_wallet_notify_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Wallet Driver',
            'first_name' => 'Wallet',
            'last_name' => 'Driver',
            'phone' => '+251911000777',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-T00777',
            'vehicle_type' => 'sedan',
            'availability' => 'offline',
            'verification_status' => 'approved',
            'wallet_balance' => 1000,
        ]);

        $request = WalletRechargeRequest::create([
            'id' => 'wr_notify_' . uniqid(),
            'driver_id' => $driver->id,
            'company_id' => $driver->company_id,
            'amount' => 2500,
            'currency' => 'ETB',
            'transaction_reference' => 'notify-' . uniqid(),
            'status' => 'PENDING',
            'submitted_by' => $driver->id,
            'submitted_at' => now(),
        ]);

        $approved = app(WalletService::class)->approveRecharge($request, 'admin_test');

        $this->assertSame('APPROVED', $approved->status);
        $this->assertDatabaseHas('driver_notifications', [
            'driver_id' => $driver->id,
            'title' => 'Payment Received',
            'category' => 'wallet',
            'type' => 'info',
        ]);
        $this->assertCount(1, $fcm->ownerCalls);
        $this->assertSame('driver', $fcm->ownerCalls[0]['ownerType']);
        $this->assertSame($driver->id, $fcm->ownerCalls[0]['ownerId']);
        $this->assertSame('Payment Received', $fcm->ownerCalls[0]['title']);
        $this->assertStringContainsString('credited with 2,500.00 ETB', $fcm->ownerCalls[0]['body']);
        $this->assertStringContainsString('3,500.00 ETB', $fcm->ownerCalls[0]['body']);
        $this->assertSame('wallet_recharge', $fcm->ownerCalls[0]['data']['type']);
        $this->assertSame('APPROVED', $fcm->ownerCalls[0]['data']['status']);
        $this->assertSame($request->id, $fcm->ownerCalls[0]['data']['requestId']);
    }
}
