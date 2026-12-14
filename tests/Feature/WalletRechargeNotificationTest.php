<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\WalletRechargeRequest;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class WalletRechargeNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_a_pending_recharge_notifies_the_driver_and_queues_fcm(): void
    {
        Bus::fake();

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
            'category' => 'wallet',
            'type' => 'info',
        ]);
        $notification = DriverNotification::where('driver_id', $driver->id)->latest('created_at')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('Wallet Recharge Approved', (string) $notification->title);
        $this->assertStringContainsString('2,500.00 ETB', (string) $notification->body);

        Bus::assertDispatched(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($driver, $request) {
            return $job->ownerType === 'driver'
                && $job->ownerId === $driver->id
                && str_contains((string) $job->title, 'Wallet Recharge Approved')
                && str_contains((string) $job->body, '2,500.00 ETB')
                && ($job->data['type'] ?? null) === 'wallet_deposit_approved'
                && ($job->data['deposit_id'] ?? null) === $request->id
                && ($job->data['screen'] ?? null) === 'wallet'
                && ($job->data['currency'] ?? null) === 'ETB'
                && ($job->data['status'] ?? null) === 'APPROVED';
        });
    }
}
