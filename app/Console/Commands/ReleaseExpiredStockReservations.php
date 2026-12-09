<?php

namespace App\Console\Commands;

use App\Services\Stock\ExpiredReservationReleaser;
use Illuminate\Console\Command;

class ReleaseExpiredStockReservations extends Command
{
    protected $signature = 'stock:release-expired-reservations';

    protected $description = 'Release stock reservations whose 30-minute hold has expired';

    public function handle(ExpiredReservationReleaser $releaser): int
    {
        $limit = max(1, (int) config('stock.opportunistic_release.limit', 200));
        $released = 0;

        // Drain in batches so the command keeps its old "release everything
        // due" behaviour while the request path stays bounded per interval.
        while (($batch = $releaser->releaseDue($limit)) > 0) {
            $released += $batch;
        }

        $this->info("Released {$released} expired stock reservation(s).");

        return self::SUCCESS;
    }
}
