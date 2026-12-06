<?php

namespace App\Support;

use InvalidArgumentException;
use JsonException;

/**
 * Aritmetika kuantitas inventori/stok pada skala 3 desimal (decimal(10,3)).
 *
 * Batas kolom: 7 digit bulat + 3 digit desimal, yaitu -9.999.999,999 sampai
 * 9.999.999,999. Nilai di luar batas ditolak dengan InvalidArgumentException.
 *
 * Kebijakan pembulatan:
 * - normalize()/format(): half-up, yaitu digit ke-4 >= 5 dibulatkan menjauhi nol.
 * - truncate(): digit setelah desimal ke-3 dibuang (pembulatan ke arah nol).
 *
 * Semua penjumlahan, pengurangan, dan perbandingan memakai bcmath pada string
 * kanonis; tidak ada perbandingan float `==` dan tidak ada pembulatan float.
 * Operasi aritmetika menghasilkan paling banyak 3 digit desimal karena operand
 * sudah dinormalisasi lebih dahulu.
 *
 * String masukan harus berupa angka desimal polos: opsional tanda +/-, digit
 * bulat, dan opsional titik desimal. Pemisah ribuan, koma desimal, notasi
 * eksponen, dan garis bawah ditolak. Spasi di awal/akhir diabaikan. Float
 * dikonversi ke representasi desimal terpendek lebih dahulu lalu dibulatkan
 * ke 3 desimal; gunakan string bila nilai harus eksak.
 *
 * Kelas ini membutuhkan ekstensi ext-bcmath.
 */
final class Quantity
{
    /** Jumlah digit desimal yang disimpan kolom decimal(10,3). */
    public const SCALE = 3;

    /** Jumlah digit bulat maksimum pada decimal(10,3). */
    public const MAX_INTEGER_DIGITS = 7;

    /** Nilai maksimum yang muat pada decimal(10,3). */
    public const MAX = '9999999.999';

    /** Nilai minimum yang muat pada decimal(10,3). */
    public const MIN = '-9999999.999';

    /**
     * Normalisasi nilai ke bentuk kanonis 3 desimal dengan pembulatan half-up
     * menjauhi nol, mis. "1.2345" => "1.235" dan "-1.2345" => "-1.235".
     */
    public static function normalize(string|int|float $value): string
    {
        return self::toScale(self::parseParts($value), roundHalfUp: true);
    }

    /**
     * Alias normalize(): bentuk kanonis untuk disimpan atau dibandingkan.
     */
    public static function format(string|int|float $value): string
    {
        return self::normalize($value);
    }

    /**
     * Potong ke 3 desimal dengan pembulatan ke arah nol, mis. "1.2349" =>
     * "1.234" dan "-1.2349" => "-1.234".
     */
    public static function truncate(string|int|float $value): string
    {
        return self::toScale(self::parseParts($value), roundHalfUp: false);
    }

    /**
     * Jumlahkan dua kuantitas secara eksak, mis. add(0.1, 0.2) => "0.300".
     */
    public static function add(string|int|float $left, string|int|float $right): string
    {
        return self::fromBcmath(bcadd(
            self::normalize($left),
            self::normalize($right),
            self::SCALE,
        ));
    }

    /**
     * Kurangkan dua kuantitas secara eksak, mis. sub("0.1", "0.2") => "-0.100".
     */
    public static function sub(string|int|float $left, string|int|float $right): string
    {
        return self::fromBcmath(bcsub(
            self::normalize($left),
            self::normalize($right),
            self::SCALE,
        ));
    }

    /**
     * Bandingkan dua kuantitas: -1 bila kiri < kanan, 0 bila sama, 1 bila kiri > kanan.
     */
    public static function compare(string|int|float $left, string|int|float $right): int
    {
        return bccomp(
            self::normalize($left),
            self::normalize($right),
            self::SCALE,
        );
    }

    public static function equals(string|int|float $left, string|int|float $right): bool
    {
        return self::compare($left, $right) === 0;
    }

    public static function isZero(string|int|float $value): bool
    {
        return bccomp(self::normalize($value), '0', self::SCALE) === 0;
    }

    public static function isNegative(string|int|float $value): bool
    {
        return bccomp(self::normalize($value), '0', self::SCALE) < 0;
    }

    public static function isPositive(string|int|float $value): bool
    {
        return bccomp(self::normalize($value), '0', self::SCALE) > 0;
    }

    /**
     * Kembalikan nilai terkecil dalam bentuk kanonis.
     */
    public static function min(string|int|float $left, string|int|float $right): string
    {
        $left = self::normalize($left);
        $right = self::normalize($right);

        return bccomp($left, $right, self::SCALE) <= 0 ? $left : $right;
    }

    /**
     * Kembalikan nilai terbesar dalam bentuk kanonis.
     */
    public static function max(string|int|float $left, string|int|float $right): string
    {
        $left = self::normalize($left);
        $right = self::normalize($right);

        return bccomp($left, $right, self::SCALE) >= 0 ? $left : $right;
    }

    /**
     * @return array{negative: bool, integer: string, fraction: string}
     */
    private static function parseParts(string|int|float $value): array
    {
        $raw = match (true) {
            is_int($value) => (string) $value,
            is_float($value) => self::floatToDecimal($value),
            default => trim($value),
        };

        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $raw, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Kuantitas [%s] tidak valid; gunakan angka desimal polos tanpa pemisah ribuan, koma, atau eksponen.',
                $raw,
            ));
        }

        $integer = ltrim($matches[2], '0');

        return [
            'negative' => $matches[1] === '-',
            'integer' => $integer === '' ? '0' : $integer,
            'fraction' => $matches[3] ?? '',
        ];
    }

    /**
     * Konversi float ke desimal tanpa memakai pembulatan float. json_encode()
     * memberi representasi terpendek yang round-trip; notasi eksponen lalu
     * diperluas menjadi angka desimal biasa agar dapat diproses bcmath.
     */
    private static function floatToDecimal(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('Kuantitas float harus berhingga; NAN dan INF tidak didukung.');
        }

        try {
            $encoded = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Kuantitas float tidak dapat dikonversi ke desimal.',
                0,
                $exception,
            );
        }

        if (! is_string($encoded)) {
            throw new InvalidArgumentException('Kuantitas float tidak dapat dikonversi ke desimal.');
        }

        return self::expandExponent($encoded);
    }

    private static function expandExponent(string $value): string
    {
        $parts = explode('e', strtolower($value), 2);

        if (count($parts) === 1) {
            return $value;
        }

        [$mantissa, $exponent] = $parts;
        $exponent = (int) $exponent;
        $sign = '';

        if ($mantissa[0] === '-' || $mantissa[0] === '+') {
            $sign = $mantissa[0] === '-' ? '-' : '';
            $mantissa = substr($mantissa, 1);
        }

        [$integer, $fraction] = array_pad(explode('.', $mantissa, 2), 2, '');
        $digits = $integer.$fraction;
        $point = strlen($integer) + $exponent;

        if ($point <= 0) {
            $value = '0.'.str_repeat('0', -$point).$digits;
        } elseif ($point >= strlen($digits)) {
            $value = $digits.str_repeat('0', $point - strlen($digits));
        } else {
            $value = substr($digits, 0, $point).'.'.substr($digits, $point);
        }

        return $sign.$value;
    }

    /**
     * @param  array{negative: bool, integer: string, fraction: string}  $parts
     */
    private static function toScale(array $parts, bool $roundHalfUp): string
    {
        $fraction = $parts['fraction'];
        $roundUp = false;

        if (strlen($fraction) > self::SCALE) {
            $roundUp = $roundHalfUp && (int) $fraction[self::SCALE] >= 5;
            $fraction = substr($fraction, 0, self::SCALE);
        } else {
            $fraction = str_pad($fraction, self::SCALE, '0');
        }

        $magnitude = $parts['integer'].'.'.$fraction;

        if ($roundUp) {
            $magnitude = bcadd($magnitude, '0.001', self::SCALE);
        }

        $value = $parts['negative'] ? '-'.$magnitude : $magnitude;

        self::assertWithinBounds($value);

        if (bccomp($value, '0', self::SCALE) === 0) {
            return '0.000';
        }

        return $value;
    }

    /**
     * Hasil bcmath selalu memiliki tepat SCALE digit desimal; rapikan nol
     * negatif dan tolak overflow sebelum nilai dikembalikan.
     */
    private static function fromBcmath(string $value): string
    {
        self::assertWithinBounds($value);

        if (bccomp($value, '0', self::SCALE) === 0) {
            return '0.000';
        }

        return $value;
    }

    private static function assertWithinBounds(string $value): void
    {
        if (bccomp($value, self::MAX, self::SCALE) > 0 || bccomp($value, self::MIN, self::SCALE) < 0) {
            throw new InvalidArgumentException(sprintf(
                'Kuantitas [%s] di luar batas decimal(10,3) [%s..%s].',
                $value,
                self::MIN,
                self::MAX,
            ));
        }
    }
}
