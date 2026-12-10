<?php

namespace App\Models;

use App\Enums\ReportExportStatus;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportExport extends Model
{
    use HasPublicId;

    /**
     * Penanda ekspor sinkron: tidak ada berkas yang disimpan. Nilai `disk`
     * dipertahankan sebagai sentinel agar baris audit lama dan baru tetap
     * dapat dibedakan tanpa migrasi; `path` dibiarkan null.
     */
    public const DISK_STREAMED = 'sync';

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
