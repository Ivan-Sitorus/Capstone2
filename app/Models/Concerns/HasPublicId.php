<?php

namespace App\Models\Concerns;

use App\Support\PublicId;

/**
 * Membuat `public_id` UUID v4 saat model dibuat dan memakai kolom itu sebagai
 * route key.
 *
 * Nilai yang sudah ada tidak pernah ditimpa, sehingga baris hasil backfill
 * maupun nilai eksplisit dari importer tetap stabil. Kolom database tetap
 * nullable; kewajiban nilai ada di application layer.
 */
trait HasPublicId
{
    protected static function bootHasPublicId(): void
    {
        static::creating(static function (self $model): void {
            if (blank($model->getAttribute(PublicId::COLUMN))) {
                $model->setAttribute(PublicId::COLUMN, PublicId::generate());
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return PublicId::COLUMN;
    }
}
