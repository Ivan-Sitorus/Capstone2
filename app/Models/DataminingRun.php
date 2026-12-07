<?php

namespace App\Models;

use App\Enums\DataminingRunStatus;
use App\Models\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class DataminingRun extends Model
{
    use HasPublicId;

    protected $fillable = [
        'type',
        'status',
        'parameters',
        'payload',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'payload' => 'array',
        ];
    }

    public static function latestCompleted(string $type): ?self
    {
        return static::query()
            ->where('type', $type)
            ->where('status', DataminingRunStatus::Completed->value)
            ->latest()
            ->first();
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [
            DataminingRunStatus::Completed->value,
            DataminingRunStatus::Failed->value,
        ], true);
    }

    public static function latest(string $type): ?self
    {
        return static::query()
            ->where('type', $type)
            ->latest()
            ->first();
    }

    public static function completedHistory(string $type, int $limit = 3): Collection
    {
        return static::query()
            ->where('type', $type)
            ->where('status', DataminingRunStatus::Completed->value)
            ->latest()
            ->limit($limit)
            ->get();
    }
}
