<?php

namespace App\Console\Commands;

use App\Services\Stock\StockReservationService;
use Illuminate\Console\Command;

class ReleaseExpiredStockReservations extends Command
{
    protected $signature = 'stock:release-expired-reservations';

    protected $description = 'Release stock reservations whose 30-minute hold has expired';

    public function handle(StockReservationService $reservations): int
    {
        $released = $reservations->releaseExpired();

        $this->info("Released {$released} expired stock reservation(s).");

        return self::SUCCESS;
    }
}
