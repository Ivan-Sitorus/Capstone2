<?php

namespace App\Models;

use App\Enums\ReportExportStatus;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportExport extends Model
{
    use HasPublicId;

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

    public function isDownloadable(): bool
    {
        return $this->status === ReportExportStatus::Completed
            && is_string($this->path)
            && $this->path !== ''
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
