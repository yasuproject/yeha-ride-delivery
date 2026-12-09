<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\DriverController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PassengerController;
use App\Http\Controllers\Api\V1\PlaceController;
use App\Http\Controllers\Api\V1\RideController;
use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Controllers\Api\V1\SupportController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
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
        Route::post('auth/change-password', [\App\Http\Controllers\Api\V1\PublicDriverAuthController::class, 'changePassword']);

        // Places: public read for destination suggestions. Management writes
        // are staff-only and live in the authenticated dashboard routes.
        Route::get('places/categories', [PlaceController::class, 'categories']);
        Route::get('places', [PlaceController::class, 'index']);
        Route::get('places/{place}', [PlaceController::class, 'show']);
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

        // Dispatch, rides & deliveries
        Route::get('rides', [RideController::class, 'index']);
        Route::post('dispatch/bookings', [RideController::class, 'storeBooking']);
        Route::post('dispatch/{ride}/assign', [RideController::class, 'assign']);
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
        Route::get('notification-templates', [NotificationController::class, 'templates']);

        // Destination places (managed from the operations dashboard).
        Route::post('places', [PlaceController::class, 'store']);
        Route::patch('places/{place}', [PlaceController::class, 'update']);
        Route::delete('places/{place}', [PlaceController::class, 'destroy']);

        // RBAC, audit & settings
        Route::get('roles', [SettingController::class, 'roles']);
        Route::patch('roles/{roleKey}/permissions', [SettingController::class, 'togglePermission']);
        Route::get('audit-logs', [SettingController::class, 'auditLogs']);
    });
});
