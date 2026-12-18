<?php

use App\Services\DispatchOfferService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Expire unanswered dispatch offers every minute and cascade each searching
// ride to the next nearest online driver, even when the offered driver
// ignores the alert.
Schedule::call(function () {
    app(DispatchOfferService::class)->expireStaleOffers();
})->everyMinute()->name('dispatch.expire-stale-offers');

Schedule::command('yeha:housekeeping --days=14')->dailyAt('03:10')->name('yeha.housekeeping');
