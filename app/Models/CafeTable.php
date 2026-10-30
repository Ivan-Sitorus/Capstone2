<?php

namespace App\Models;

use App\Support\ShortCode;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

class CafeTable extends Model
{
    use SoftDeletes;

    protected $table = 'cafe_tables';

    /** Jumlah maksimum percobaan menyimpan meja dengan short code unik. */
    private const MAX_CODE_ATTEMPTS = 5;

    protected $fillable = ['table_number', 'short_code'];

    protected function casts(): array
    {
        return [];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'table_id');
    }

    public function getQrUrlAttribute(): string
    {
        return route('customer.identity', ['table' => $this->short_code]);
    }

    public function getQrSvgAttribute(): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::L,
            'outputBase64' => false,
        ]);

        return (new QRCode($options))->render($this->qr_url);
    }

    public function getQrSvgDataUriAttribute(): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->qr_svg);
    }

    public function getQrPngDataUriAttribute(): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::L,
            'outputBase64' => true,
            'scale' => 10,
        ]);

        return 'data:image/png;base64,'.(new QRCode($options))->render($this->qr_url);
    }

    public function generatePngDownload(): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'eccLevel' => EccLevel::L,
            'scale' => 10,
        ]);

        $raw = (new QRCode($options))->render($this->qr_url);

        // render() mengembalikan data:image/png;base64,XXXX: buang prefiksnya
        $base64 = substr($raw, strpos($raw, ',') + 1);

        return base64_decode($base64);
    }

    /**
     * Buat meja, ulangi hanya saat short code yang dihasilkan menabrak
     * unique constraint. Pelanggaran unik lain (misalnya table_number) dibiarkan naik.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes = [])
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return static::query()->withSavepointIfNeeded(
                    fn () => static::query()->create($attributes),
                );
            } catch (UniqueConstraintViolationException $e) {
                if (! static::isShortCodeViolation($e)) {
                    throw $e;
                }

                if ($attempt >= self::MAX_CODE_ATTEMPTS) {
                    throw new RuntimeException(
                        'Gagal membuat kode meja unik setelah '.self::MAX_CODE_ATTEMPTS.' percobaan.',
                        0,
                        $e,
                    );
                }
            }
        }
    }

    public static function generateShortCode(): string
    {
        do {
            $code = ShortCode::generate();
        } while (static::withTrashed()->where('short_code', $code)->exists());

        return $code;
    }

    protected static function isShortCodeViolation(UniqueConstraintViolationException $e): bool
    {
        if (! empty($e->columns)) {
            return in_array('short_code', $e->columns, true);
        }

        return str_contains((string) $e->index, 'short_code');
    }

    protected static function booted(): void
    {
        static::creating(function (CafeTable $table) {
            if (empty($table->short_code)) {
                $table->short_code = static::generateShortCode();
            }
        });
    }
}
