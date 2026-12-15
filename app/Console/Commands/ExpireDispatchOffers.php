<?php

namespace App\Console\Commands;

use App\Services\DispatchMatchingService;
use Illuminate\Console\Command;

class ExpireDispatchOffers extends Command
{
    protected $signature = 'dispatch:expire-offers';
    protected $description = 'Expire pending dispatch offers and dispatch next eligible drivers';

    public function handle(DispatchMatchingService $matching): int
    {
        $count = $matching->expirePending();
        $this->info("Expired {$count} dispatch offer(s).");
        return self::SUCCESS;
    }
}
