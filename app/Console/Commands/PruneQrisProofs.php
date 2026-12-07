<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\StorageUrl;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Hapus berkas bukti QRIS yang sudah melewati masa retensi.
 *
 * Hanya berkas pada disk logis `private` yang dihapus. Baris `orders` dan
 * `order_payments` tidak pernah dihapus; kolom `payment_proof` dikosongkan
 * setelah berkas berhasil dihapus agar tidak menyimpan path yatim.
 *
 * Tidak ada operasi berkas di dalam transaksi database: command membaca batch
 * order, menghapus berkas di luar transaksi, lalu mengosongkan referensi baris
 * tersebut. Pengulangan command aman karena baris tanpa `payment_proof` tidak
 * lagi menjadi kandidat.
 */
class PruneQrisProofs extends Command
{
    public const RETENTION_DAYS = 90;

    public const DEFAULT_BATCH = 200;

    protected $signature = 'qris:prune
        {--dry-run : Hitung bukti yang akan dihapus tanpa menghapus berkas}
        {--days= : Retensi hari setelah order selesai (default 90)}
        {--batch= : Jumlah order per batch (default 200)}';

    protected $description = 'Hapus file bukti QRIS lebih dari 90 hari setelah order selesai';

    public function handle(): int
    {
        $days = $this->option('days') === null
            ? self::RETENTION_DAYS
            : max(1, (int) $this->option('days'));
        $batch = $this->option('batch') === null
            ? self::DEFAULT_BATCH
            : max(1, (int) $this->option('batch'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = Carbon::now()->subDays($days);

        $logicalDisk = StorageUrl::PRIVATE;
        $physicalDisk = StorageUrl::disk($logicalDisk);
        $disk = Storage::disk($physicalDisk);

        $candidates = 0;
        $deleted = 0;
        $failed = 0;

        $this->candidateQuery($cutoff)
            ->chunkById($batch, function ($orders) use (
                $disk,
                $dryRun,
                &$candidates,
                &$deleted,
                &$failed,
            ): void {
                foreach ($orders as $order) {
                    $candidates++;
                    $path = (string) $order->payment_proof;

                    if ($path === '') {
                        if (! $dryRun) {
                            $this->clearProofReference($order->id, $path);
                        }

                        continue;
                    }

                    if (! $dryRun) {
                        try {
                            $removed = $disk->delete($path);
                        } catch (Throwable $exception) {
                            $failed++;
                            $this->warn(sprintf(
                                'Gagal menghapus [%s] untuk order [%s]: %s',
                                $path,
                                $order->id,
                                $exception->getMessage(),
                            ));

                            report($exception);

                            continue;
                        }

                        if (! $removed) {
                            $failed++;
                            $this->warn(sprintf(
                                'Gagal menghapus [%s] untuk order [%s].',
                                $path,
                                $order->id,
                            ));

                            continue;
                        }

                        // Berkas sudah hilang; kosongkan referensi agar run
                        // berikutnya tidak memproses baris yang sama lagi.
                        $this->clearProofReference($order->id, $path);
                    }

                    $deleted++;
                }
            });

        $this->info(sprintf(
            '%s %d QRIS proof file(s) older than %d day(s) on logical disk [%s -> %s], batch %d.',
            $dryRun ? 'Would delete' : 'Deleted',
            $dryRun ? $candidates : $deleted,
            $days,
            $logicalDisk,
            $physicalDisk,
            $batch,
        ));

        if ($failed > 0) {
            $this->warn(sprintf(
                'Order and payment records retained; %d file(s) could not be removed.',
                $failed,
            ));
        }

        return self::SUCCESS;
    }

    /**
     * Order selesai/batal yang bukti QRIS-nya sudah melewati cutoff.
     *
     * Timestamp terminal yang dipakai adalah `completed_at` untuk status
     * `completed` dan `cancelled_at` untuk status `cancelled`. Baris tanpa
     * timestamp terminal tidak pernah dipangkas karena umurnya tidak pasti.
     */
    private function candidateQuery(Carbon $cutoff): Builder
    {
        return Order::query()
            ->select(['id', 'payment_proof'])
            ->whereNotNull('payment_proof')
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where(function (Builder $completed) use ($cutoff): void {
                    $completed->where('status', OrderStatus::Completed->value)
                        ->where('completed_at', '<', $cutoff);
                })->orWhere(function (Builder $cancelled) use ($cutoff): void {
                    $cancelled->where('status', OrderStatus::Cancelled->value)
                        ->where('cancelled_at', '<', $cutoff);
                });
            });
    }

    /**
     * Kosongkan referensi berkas tanpa menyentuh baris pembayaran/order lain.
     */
    private function clearProofReference(int $orderId, string $path): void
    {
        Order::query()
            ->whereKey($orderId)
            ->where('payment_proof', $path)
            ->update(['payment_proof' => null]);
    }
}
