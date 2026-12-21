<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\DriverController;
use App\Http\Controllers\Api\V1\DriverPassengerController;
use App\Http\Controllers\Api\V1\DriverTripController;
use App\Http\Controllers\Api\V1\FareController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\RouteController;
use App\Http\Controllers\Api\V1\PassengerController;
use App\Http\Controllers\Api\V1\PlaceController;
use App\Http\Controllers\Api\V1\RideController;
use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Controllers\Api\V1\SupportController;
use App\Http\Controllers\Api\V1\DriverWalletController;
use App\Http\Controllers\Api\V1\AdminWalletController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('public/settings', [SettingController::class, 'getPublicSettings']);
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login']);
        Route::post('demo-role', [AuthController::class, 'demoRole']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('otp/request', [AuthController::class, 'requestOtp']);
    });

    Route::prefix('public')->group(function () {
        Route::post('drivers/register', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'register']);
        Route::post('uploads/driver-document', [\App\Http\Controllers\Api\V1\PublicDriverUploadController::class, 'store']);
        Route::post('auth/check-phone', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'checkPhone']);
        Route::post('auth/otp/send', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'sendOtp']);
        Route::post('auth/otp/verify', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'verifyOtp']);
        Route::post('auth/login', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'login']);
        Route::post('auth/reset-password', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'resetPassword']);
        Route::post('drivers/profile', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'profile']);
        Route::post('drivers/profile/update', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'updateProfile']);
    Route::get('app/update', [\App\Http\Controllers\Api\V1\AppUpdateController::class, 'show']);
        Route::post('auth/change-password', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'changePassword']);

        // Places: public read for destination suggestions. Management writes
        // are staff-only and live in the authenticated dashboard routes.
        Route::get('places/categories', [PlaceController::class, 'categories']);
        Route::get('places', [PlaceController::class, 'index']);
        Route::get('places/{place}', [PlaceController::class, 'show']);

        // Pricing and road routing for the start-trip quote. Both are public
        // because they contain no passenger data, but they are rate limited.
        Route::get('fares', [FareController::class, 'index'])->middleware('throttle:60,1');
        Route::post('fares/estimate', [FareController::class, 'estimate'])->middleware('throttle:120,1');
        Route::post('routes/estimate', [RouteController::class, 'estimate'])->middleware('throttle:60,1');
    });

    // Driver-app bookings and realtime availability. Authentication is the
    // per-driver bearer token issued by public login, not staff sanctum.
    Route::middleware('driver.token')->prefix('driver')->group(function () {
        Route::post('location', [\App\Http\Controllers\Api\V1\DriverLocationController::class, 'update'])->middleware('throttle:120,1');
        Route::post('trips', [DriverTripController::class, 'store'])->middleware('throttle:30,1');
        Route::get('trips/active', [DriverTripController::class, 'active'])->middleware('throttle:120,1');
        Route::get('passengers/lookup', [DriverPassengerController::class, 'lookup'])
            ->middleware('throttle:120,1');
        Route::post('passengers', [DriverPassengerController::class, 'store'])
            ->middleware('throttle:60,1');
        Route::get('trips/{ride}', [DriverTripController::class, 'show'])->middleware('throttle:120,1');
        Route::post('trips/{ride}/start', [DriverTripController::class, 'start'])->middleware('throttle:60,1');
        Route::post('trips/{ride}/arriving', [DriverTripController::class, 'arriving'])->middleware('throttle:60,1');
        Route::post('trips/{ride}/arrived', [DriverTripController::class, 'arrived'])->middleware('throttle:60,1');
        Route::post('trips/{ride}/track', [DriverTripController::class, 'track'])->middleware('throttle:240,1');
        Route::post('trips/{ride}/complete', [DriverTripController::class, 'complete'])->middleware('throttle:30,1');

        Route::get('availability', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'show']);
        Route::post('availability', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'update']);
        Route::post('availability/heartbeat', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'heartbeat']);
        Route::get('realtime/config', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'config']);
        Route::post('realtime/ably-token', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'token']);

        // SOS alerts (driver app)
        Route::get('sos', [\App\Http\Controllers\Api\V1\SosAlertController::class, 'myAlerts']);
        Route::post('sos', [\App\Http\Controllers\Api\V1\SosAlertController::class, 'store'])->middleware('throttle:10,1');

        // Driver app data (production; DB-backed)
        Route::get('bootstrap', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'bootstrap']);
        Route::get('summary', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'summary']);
        Route::get('notifications', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'notifications']);
        Route::post('notifications/{id}/read', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'markNotificationRead']);
        Route::post('notifications/read-all', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'markAllNotificationsRead']);
        Route::get('documents', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'documents']);
        Route::post('documents', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'upsertDocument']);
        Route::get('vehicles', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'vehicles']);
        Route::post('vehicles', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'storeVehicle']);
        Route::patch('vehicles/{id}', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'updateVehicle']);
        Route::post('vehicles/{id}/activate', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'activateVehicle']);
        Route::get('tickets', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'tickets']);
        Route::post('tickets', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'storeTicket']);
        Route::post('tickets/{id}/reply', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'replyTicket']);
        Route::get('settings', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'getSettings']);
        Route::patch('settings', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'updateSettings']);
        Route::post('payouts', [\App\Http\Controllers\Api\V1\DriverAppController::class, 'requestPayout']);
        Route::post('device-token', [DeviceTokenController::class, 'storeDriverToken']);

        // Driver wallet
        Route::get('wallet', [DriverWalletController::class, 'show']);
        Route::get('wallet/transactions', [DriverWalletController::class, 'transactions']);
        Route::get('wallet/banks', [DriverWalletController::class, 'banks']);
        Route::get('wallet/recharges', [DriverWalletController::class, 'recharges']);
        Route::post('wallet/recharge', [DriverWalletController::class, 'recharge']);
        Route::get('wallet/settings', [DriverWalletController::class, 'settings']);

        // Dispatch Center telephone bookings: nearby-driver offers pushed via
        // Ably/FCM, polled here as a fallback. Token-authenticated driver app.
        Route::get('dispatch/offers', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'index']);
        Route::post('dispatch/offers/{ride}/accept', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'acceptOffer']);
        Route::post('dispatch/offers/{ride}/reject', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'rejectOffer']);
    // Compatibility aliases requested by driver app notification actions / clients.
    Route::post('requests/{ride}/accept', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'acceptOffer']);
    Route::post('requests/{ride}/reject', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'rejectOffer']);
    });

    // Same public place reads on the main API prefix so the driver app can use
    // /api/v1/places without an auth token. Must stay outside auth:sanctum.
    Route::get('places/categories', [PlaceController::class, 'categories']);
    Route::get('places', [PlaceController::class, 'index']);
    Route::get('places/{place}', [PlaceController::class, 'show']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::prefix('auth')->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
        });

        // White-label tenant management
        Route::get('companies', [CompanyController::class, 'index']);
        Route::get('companies/{company}', [CompanyController::class, 'show']);
        Route::post('companies', [CompanyController::class, 'store']);
        Route::patch('companies/{company}', [CompanyController::class, 'update']);
        Route::post('companies/{company}/logo', [CompanyController::class, 'uploadLogo']);
        Route::patch('companies/{company}/status', [CompanyController::class, 'updateStatus']);

        // Fleet & passengers
        Route::get('drivers', [DriverController::class, 'index']);
        Route::post('drivers', [DriverController::class, 'store']);
        Route::patch('drivers/{driver}', [DriverController::class, 'update']);
        Route::delete('drivers/{driver}', [DriverController::class, 'destroy']);
        Route::patch('drivers/{driver}/verification', [DriverController::class, 'updateVerification']);
        Route::patch('drivers/{driver}/availability', [DriverController::class, 'updateAvailability']);

        Route::get('passengers', [PassengerController::class, 'index']);
        Route::post('passengers', [PassengerController::class, 'store']);
        Route::patch('passengers/{passenger}', [PassengerController::class, 'update']);

        // Rides & deliveries
        Route::get('rides', [RideController::class, 'index']);
        Route::patch('rides/{ride}/status', [RideController::class, 'updateStatus']);

        Route::get('deliveries', [DeliveryController::class, 'index']);
        Route::post('deliveries', [DeliveryController::class, 'store']);
        Route::patch('deliveries/{delivery}', [DeliveryController::class, 'update']);

        // Finance & wallet
        Route::get('finance/transactions', [FinanceController::class, 'transactions']);
        Route::get('wallet/payouts', [FinanceController::class, 'payouts']);
        Route::post('wallet/payouts/{payout}', [FinanceController::class, 'processPayout']);
        Route::post('wallet/entries', [FinanceController::class, 'storeEntry']);

        // Support & notifications
        Route::get('support', [SupportController::class, 'index']);
        Route::post('support/{ticket}/notes', [SupportController::class, 'addNote']);
        Route::patch('support/{ticket}', [SupportController::class, 'updateStatus']);

        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications', [NotificationController::class, 'store']);
        Route::post('notifications/test', [NotificationController::class, 'testSend']);
        Route::get('notification-templates', [NotificationController::class, 'templates']);

        Route::post('device-token', [DeviceTokenController::class, 'storeAdminToken']);

        // Destination places (managed from the operations dashboard).
        Route::post('places', [PlaceController::class, 'store']);
        Route::patch('places/{place}', [PlaceController::class, 'update']);
        Route::delete('places/{place}', [PlaceController::class, 'destroy']);

        // Fare management. Only authenticated staff can change pricing.
        Route::patch('fares/{category}', [FareController::class, 'update']);

        // Dispatch Center
        Route::prefix('dispatch')->group(function () {
            Route::get('passengers/search', [\App\Http\Controllers\Api\V1\DispatchController::class, 'searchPassengers']);
            Route::post('quotes', [\App\Http\Controllers\Api\V1\DispatchController::class, 'estimateQuote']);
            Route::post('rides', [\App\Http\Controllers\Api\V1\DispatchController::class, 'storeRide']);
            Route::get('rides/{ride}/status', [\App\Http\Controllers\Api\V1\DispatchController::class, 'rideStatus']);
            Route::get('rides/{ride}/drivers', [\App\Http\Controllers\Api\V1\DispatchController::class, 'nearbyDrivers']);
            Route::post('rides/{ride}/offer', [\App\Http\Controllers\Api\V1\DispatchController::class, 'sendOffer']);
            Route::post('rides/{ride}/offer-next', [\App\Http\Controllers\Api\V1\DispatchController::class, 'offerNext']);
            Route::get('stats', [\App\Http\Controllers\Api\V1\DispatchController::class, 'getStats']);
            Route::get('offers', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'index']);
            Route::post('rides/{ride}/assign', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'assign']);
            Route::post('rides/{ride}/cancel', [\App\Http\Controllers\Api\V1\DriverDispatchController::class, 'cancel']);
        });

        // SOS alerts (admin)
        Route::get('sos-alerts', [\App\Http\Controllers\Api\V1\SosAlertController::class, 'index']);
        Route::patch('sos-alerts/{id}', [\App\Http\Controllers\Api\V1\SosAlertController::class, 'update']);

        // Wallet management (admin)
        Route::get('admin/wallet/overview', [AdminWalletController::class, 'overview']);
        Route::get('admin/wallet/recharges', [AdminWalletController::class, 'recharges']);
        Route::post('admin/wallet/recharges/{id}/approve', [AdminWalletController::class, 'approve']);
        Route::post('admin/wallet/recharges/{id}/reject', [AdminWalletController::class, 'reject']);
        Route::get('admin/wallet/drivers', [AdminWalletController::class, 'driverWallets']);
        Route::get('admin/wallet/transactions', [AdminWalletController::class, 'transactions']);
        Route::get('admin/wallet/settings', [AdminWalletController::class, 'settings']);
        Route::put('admin/wallet/settings', [AdminWalletController::class, 'updateSettings']);
        Route::get('admin/wallet/banks', [AdminWalletController::class, 'banks']);
        Route::post('admin/wallet/banks', [AdminWalletController::class, 'storeBank']);
        Route::put('admin/wallet/banks/{id}', [AdminWalletController::class, 'updateBank']);
        Route::delete('admin/wallet/banks/{id}', [AdminWalletController::class, 'deleteBank']);

        // RBAC, audit & settings
        Route::get('roles', [SettingController::class, 'roles']);
        Route::patch('roles/{roleKey}/permissions', [SettingController::class, 'togglePermission']);
        Route::get('users', [\App\Http\Controllers\Api\V1\UserController::class, 'index']);
        Route::post('users', [\App\Http\Controllers\Api\V1\UserController::class, 'store']);
        Route::patch('users/{user}', [\App\Http\Controllers\Api\V1\UserController::class, 'update']);
        Route::get('audit-logs', [SettingController::class, 'auditLogs']);
        Route::get('settings/fcm', [SettingController::class, 'getFcmSettings']);
        Route::put('settings/fcm', [SettingController::class, 'updateFcmSettings']);
        Route::get('settings/maps', [SettingController::class, 'getMapsSettings']);
        Route::put('settings/maps', [SettingController::class, 'updateMapsSettings']);
        Route::get('settings/ably', [SettingController::class, 'getAblySettings']);
        Route::put('settings/ably', [SettingController::class, 'updateAblySettings']);
        Route::get('settings/app-update', [SettingController::class, 'getAppUpdateSettings']);
        Route::put('settings/app-update', [SettingController::class, 'updateAppUpdateSettings']);

        // Admin realtime (Ably)
        Route::get('admin/realtime/config', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'adminConfig']);
        Route::post('admin/realtime/ably-token', [\App\Http\Controllers\Api\V1\DriverAvailabilityController::class, 'adminToken']);
    });
});

