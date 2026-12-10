<?php

namespace App\Models;

use App\Enums\ReportExportStatus;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

class ReportExport extends Model
{
    use HasPublicId;

    /**
     * Penanda ekspor sinkron: tidak ada berkas yang disimpan. Nilai `disk`
     * dipertahankan sebagai sentinel agar baris audit lama dan baru tetap
     * dapat dibedakan tanpa migrasi; `path` dibiarkan null.
     */
    public const DISK_STREAMED = 'sync';

    /**
     * Batas umur baris `processing` sebelum dianggap yatim. Request streaming
     * Vercel dibatasi 300 detik; 10 menit memberi ruang untuk antrean request,
     * penulisan audit terakhir, dan clock skew antar instance.
     */
    public const STALE_PROCESSING_SECONDS = 600;

    /** Jeda minimum antar sapuan opportunistic per proses. */
    public const STALE_SWEEP_INTERVAL_SECONDS = 60;

    /** Jumlah maksimum baris yang disapu satu request agar tetap murah. */
    public const STALE_SWEEP_LIMIT = 100;

    protected $fillable = [
        'user_id',
        'report_type',
        'date_from',
        'date_to',
        'status',
        'rows',
        'disk',
        'path',
        'error',
        'started_at',
        'finished_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'status' => ReportExportStatus::class,
            'rows' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Tandai ekspor `processing` yang sudah melewati batas umur sebagai gagal.
     *
     * Satu conditional UPDATE: subquery hanya memilih kandidat, sedangkan WHERE
     * luar mengulang seluruh filter. Dua proses boleh memilih baris yang sama,
     * tetapi hanya UPDATE pertama yang mengubahnya; UPDATE kedua mencocokkan
     * nol baris. Tidak ada baca-lalu-tulis di level aplikasi.
     */
    public static function markStaleExportsFailed(int $olderThanSeconds, int $limit): int
    {
        $limit = max(1, $limit);
        $cutoff = now()->subSeconds(max(0, $olderThanSeconds));

        $query = static::query();
        self::applyStaleProcessingConditions($query, $cutoff);

        return $query
            ->whereIn('id', function (QueryBuilder $candidates) use ($cutoff, $limit): void {
                $candidates->select('id')
                    ->from('report_exports');

                self::applyStaleProcessingConditions($candidates, $cutoff);
                $candidates->orderBy('id')->limit($limit);
            })
            ->update([
                'status' => ReportExportStatus::Failed->value,
                'error' => sprintf(
                    'Ekspor tidak selesai lebih dari %d detik; ditandai gagal oleh pembersihan ekspor.',
                    max(0, $olderThanSeconds),
                ),
                'finished_at' => now(),
            ]);
    }

    /**
     * Probe murah sebelum sapuan opportunistic dijalankan.
     */
    public static function hasStaleProcessing(int $olderThanSeconds): bool
    {
        $query = static::query();
        self::applyStaleProcessingConditions(
            $query,
            now()->subSeconds(max(0, $olderThanSeconds)),
        );

        return $query->exists();
    }

    /**
     * Baris lama tanpa `started_at` tetap disapu memakai `created_at`.
     */
    private static function applyStaleProcessingConditions(
        Builder|QueryBuilder $query,
        CarbonInterface $cutoff,
    ): void {
        $query->where('status', ReportExportStatus::Processing->value)
            ->where(function (Builder|QueryBuilder $query) use ($cutoff): void {
                $query->where('started_at', '<=', $cutoff)
                    ->orWhere(function (Builder|QueryBuilder $query) use ($cutoff): void {
                        $query->whereNull('started_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function markProcessing(): void
    {
        $this->forceFill([
            'status' => ReportExportStatus::Processing,
            'started_at' => now(),
            'finished_at' => null,
            'error' => null,
        ])->save();
    }

    public function markCompleted(string $path, int $rows): void
    {
        $retentionDays = max(1, (int) config('limits.export_retention_days', 7));

        $this->forceFill([
            'status' => ReportExportStatus::Completed,
            'path' => $path,
            'rows' => $rows,
            'error' => null,
            'finished_at' => now(),
            'expires_at' => now()->addDays($retentionDays),
        ])->save();
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => ReportExportStatus::Failed,
            'error' => $error,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * Tandai gagal hanya bila baris belum Completed.
     *
     * Unduhan ulang ekspor sinkron yang sudah selesai menjalankan ulang query
     * dan stream; kegagalan pada percobaan ulang tidak boleh menimpa riwayat
     * sukses yang sudah tercatat. Status dibaca ulang dari database supaya
     * keputusan tidak memakai model yang sudah basi.
     */
    public function markFailedUnlessCompleted(string $error): void
    {
        $status = static::query()->whereKey($this->getKey())->value('status');

        if ($status === null) {
            return;
        }

        $current = $status instanceof ReportExportStatus
            ? $status
            : ReportExportStatus::tryFrom((string) $status);

        if ($current === ReportExportStatus::Completed) {
            return;
        }

        $this->markFailed($error);
    }

    /**
     * Tandai ekspor sinkron selesai tanpa menyimpan berkas.
     *
     * `started_at` diisi saat streaming dimulai dan `finished_at` diisi setelah
     * berkas selesai dialirkan. `expires_at` tetap null karena tidak ada objek
     * penyimpanan yang perlu dibersihkan; retensi baris audit tetap memakai
     * `created_at` dan dijalankan oleh `exports:cleanup`.
     */
    public function markStreamed(int $rows): void
    {
        $this->forceFill([
            'status' => ReportExportStatus::Completed,
            'disk' => self::DISK_STREAMED,
            'path' => null,
            'rows' => $rows,
            'error' => null,
            'finished_at' => now(),
            'expires_at' => null,
        ])->save();
    }

    public function isDownloadable(): bool
    {
        return $this->status === ReportExportStatus::Completed
            && is_string($this->path)
            && $this->path !== ''
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * Ekspor sinkron selesai tanpa berkas; tautan unduh akan membuat ulang
     * laporan dari query, bukan membaca objek tersimpan.
     */
    public function isStreamed(): bool
    {
        return $this->status === ReportExportStatus::Completed
            && ($this->path === null || $this->path === '');
    }
}
