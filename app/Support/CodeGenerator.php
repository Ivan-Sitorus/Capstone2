<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generator kode bisnis yang dapat dipakai ulang.
 *
 * Format kode tidak berubah:
 * - order:      ORD-DDMMYY-NNNN
 * - batch:      BAT-DDMMYY-NNN
 * - adjustment: ADJ-DDMMYY-N (format lama, tanpa padding)
 *
 * Nomor urut berikutnya diturunkan dari sufiks numerik tertinggi yang sudah
 * tersimpan pada tanggal tersebut memakai MAX(SUBSTR(...)), bukan COUNT(*).
 * Celah kode diperbolehkan; kode yang masih ada tidak boleh terulang.
 *
 * next() membaca nomor di dalam transaksi BEGIN IMMEDIATE (lihat
 * config/database.php transaction_mode) agar pembaca bersamaan tidak saling
 * menyalip. create() membungkus pembacaan nomor dan callback persist dalam
 * satu unit transaksi, sehingga alokasi dan insert menjadi atomik. Unique
 * index pada kolom kode tetap menjadi lapisan kedua: retryOnCollision() hanya
 * mengulang pelanggaran unik pada kolom kode yang dihasilkan.
 */
final class CodeGenerator
{
    public const ORDER = 'order';

    public const BATCH = 'batch';

    public const ADJUSTMENT = 'adjustment';

    /** Jumlah maksimum percobaan saat unique index menolak kode hasil generator. */
    public const MAX_ATTEMPTS = 5;

    /**
     * @var array<string, array{table: string, column: string, prefix: string, suffix_length: int}>
     */
    private const DEFINITIONS = [
        self::ORDER => [
            'table' => 'orders',
            'column' => 'order_code',
            'prefix' => 'ORD',
            'suffix_length' => 4,
        ],
        self::BATCH => [
            'table' => 'ingredient_batches',
            'column' => 'batch_code',
            'prefix' => 'BAT',
            'suffix_length' => 3,
        ],
        self::ADJUSTMENT => [
            'table' => 'stock_adjustments',
            'column' => 'code',
            'prefix' => 'ADJ',
            'suffix_length' => 0,
        ],
    ];

    private function __construct() {}

    public static function order(?DateTimeInterface $at = null): string
    {
        return self::next(self::ORDER, $at);
    }

    public static function batch(?DateTimeInterface $at = null): string
    {
        return self::next(self::BATCH, $at);
    }

    public static function adjustment(?DateTimeInterface $at = null): string
    {
        return self::next(self::ADJUSTMENT, $at);
    }

    /**
     * Hitung kode berikutnya untuk jenis kode yang diberikan.
     *
     * Pembacaan MAX berjalan di dalam transaksi BEGIN IMMEDIATE. Untuk
     * alokasi yang benar-benar atomik bersama insert, gunakan create().
     */
    public static function next(string $kind, ?DateTimeInterface $at = null): string
    {
        self::definition($kind);

        return DB::transaction(
            static fn (): string => self::nextCode($kind, $at),
            1,
        );
    }

    /**
     * Hitung kode lalu jalankan callback persist dalam satu transaksi.
     *
     * Callback menerima kode yang dihasilkan dan nomor percobaan (mulai 1).
     * Jika unique index menolak kode tersebut, transaksi di-rollback dan
     * percobaan berikutnya menghitung kode baru dari data yang sudah commit.
     *
     * @template T
     *
     * @param  callable(string, int): T  $persist
     * @return T
     */
    public static function create(
        string $kind,
        callable $persist,
        ?DateTimeInterface $at = null,
        int $maxAttempts = self::MAX_ATTEMPTS,
    ): mixed {
        self::definition($kind);

        return self::retryOnCollision(
            $kind,
            static fn (int $attempt): mixed => DB::transaction(
                static fn (): mixed => $persist(self::nextCode($kind, $at), $attempt),
                1,
            ),
            $maxAttempts,
        );
    }

    /**
     * Ulangi callback hanya ketika unique constraint menolak kolom kode jenis
     * yang diminta. Pelanggaran unik lain dan error lain langsung dilempar.
     *
     * @template T
     *
     * @param  callable(int): T  $callback
     * @return T
     */
    public static function retryOnCollision(
        string $kind,
        callable $callback,
        int $maxAttempts = self::MAX_ATTEMPTS,
    ): mixed {
        $definition = self::definition($kind);

        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Jumlah percobaan minimal 1.');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback($attempt);
            } catch (UniqueConstraintViolationException $e) {
                if (! self::isCodeCollision($definition['column'], $e)) {
                    throw $e;
                }

                if ($attempt >= $maxAttempts) {
                    throw new RuntimeException(
                        "Gagal membuat kode {$kind} unik setelah {$maxAttempts} percobaan.",
                        0,
                        $e,
                    );
                }
            }
        }
    }

    private static function nextCode(string $kind, ?DateTimeInterface $at): string
    {
        $definition = self::DEFINITIONS[$kind];
        $prefix = $definition['prefix'].'-'.($at ?? now())->format('dmy').'-';
        $offset = strlen($prefix) + 1;
        $column = $definition['column'];

        $row = DB::table($definition['table'])
            ->where($column, 'like', $prefix.'%')
            ->selectRaw(
                'COALESCE(MAX('.DbDialect::integerCast("SUBSTR({$column}, {$offset})").'), 0) AS max_suffix'
            )
            ->first();

        $next = (int) ($row->max_suffix ?? 0) + 1;

        $suffix = $definition['suffix_length'] > 0
            ? str_pad((string) $next, $definition['suffix_length'], '0', STR_PAD_LEFT)
            : (string) $next;

        return $prefix.$suffix;
    }

    /**
     * @return array{table: string, column: string, prefix: string, suffix_length: int}
     */
    private static function definition(string $kind): array
    {
        if (! isset(self::DEFINITIONS[$kind])) {
            throw new InvalidArgumentException("Jenis kode [{$kind}] tidak dikenal.");
        }

        return self::DEFINITIONS[$kind];
    }

    private static function isCodeCollision(string $column, UniqueConstraintViolationException $e): bool
    {
        if ($e->columns !== []) {
            return in_array($column, $e->columns, true);
        }

        if (is_string($e->index) && $e->index !== '') {
            return str_contains($e->index, $column);
        }

        return str_contains(strtolower($e->getMessage()), strtolower($column));
    }
}
