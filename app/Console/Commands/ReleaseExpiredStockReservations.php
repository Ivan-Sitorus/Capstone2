<?php

namespace App\Console\Commands;

use App\Services\Orders\DraftOrderReaper;
use App\Services\Orders\SubmittedOrderReaper;
use App\Services\Stock\ExpiredReservationReleaser;
use Illuminate\Console\Command;

class ReleaseExpiredStockReservations extends Command
{
    protected $signature = 'stock:release-expired-reservations';

    protected $description = 'Release expired stock reservations and reap stale draft and submitted orders';

    public function handle(
        ExpiredReservationReleaser $releaser,
        DraftOrderReaper $draftReaper,
        SubmittedOrderReaper $submittedReaper,
    ): int {
        $limit = max(1, (int) config('stock.opportunistic_release.limit', 200));
        $released = 0;
        $reaped = 0;
        $expiredSubmitted = 0;

        // Drain in batches so the command keeps its old "release everything
        // due" behaviour while the request path stays bounded per interval.
        while (($batch = $releaser->releaseDue($limit)) > 0) {
            $released += $batch;
        }

        // Abandoned drafts cannot outlive their reservation TTL; remove them
        // after the release pass so any expired hold rows are already handled.
        while (($batch = $draftReaper->reapDue($limit)) > 0) {
            $reaped += $batch;
        }

        // Submitted orders not accepted by the cashier within the acceptance
        // TTL are cancelled and their stock hold released.
        while (($batch = $submittedReaper->reapDue($limit)) > 0) {
            $expiredSubmitted += $batch;
        }

        $this->info("Released {$released} expired stock reservation(s).");

        if ($reaped > 0) {
            $this->info("Reaped {$reaped} stale draft order(s).");
        }

        if ($expiredSubmitted > 0) {
            $this->info("Cancelled {$expiredSubmitted} unaccepted submitted order(s).");
        }

        return self::SUCCESS;
    }
}
