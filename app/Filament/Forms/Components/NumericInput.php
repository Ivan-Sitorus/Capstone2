<?php

namespace App\Filament\Forms\Components;

use App\Enums\Unit;
use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;

/**
 * Pembantu untuk semua input numerik di form Filament.
 *
 * Nilai yang ditampilkan memakai format Indonesia (titik ribuan, koma desimal)
 * lewat mask Alpine $money, sedangkan nilai yang disimpan tetap kanonik
 * (titik desimal, tanpa pemisah ribuan).
 *
 * Penting: JANGAN memakai numeric()/stripCharacters('.') bersamaan di sini.
 * NumberStateCast milik numeric() membuang SEMUA titik saat hidrasi, sehingga
 * nilai desimal DB seperti "0.015" berubah menjadi 15 (galat ×1000). Parsing
 * Indonesia dilakukan eksplisit di normalizeState() dan formatting DB
 * dilakukan eksplisit di formatState().
 */
class NumericInput
{
    /**
     * Terapkan konfigurasi numerik lengkap ke TextInput:
     * type text (agar mask bekerja) + inputmode + mask ribuan/desimal
     * + format tampilan Indonesia + aturan dinamis (max + decimal/integer)
     * + normalisasi input Indonesia saat validasi & penyimpanan.
     *
     * Menerima nama field (dibuat via TextInput::make()) atau TextInput yang sudah ada,
     * mengikuti idiom Builder Laravel: normalkan tipe union dengan pemeriksaan instanceof.
     *
     * @param  string | TextInput  $input  nama field atau instance TextInput siap pakai
     * @param  int  $maxDigits  jumlah digit bilangan bulat (mis. 6 = maks 999.999, 9 = maks 999.999.999)
     * @param  int  $precision  digit desimal (0 = bilangan bulat, 3 = maks 3 desimal)
     */
    public static function apply(string|TextInput $input, int $maxDigits, int $precision): TextInput
    {
        $input = $input instanceof TextInput ? $input : TextInput::make($input);

        return $input
            ->type('text')
            ->inputMode($precision > 0 ? 'decimal' : 'numeric')
            ->mask(static::mask($precision))
            ->formatStateUsing(fn ($state) => static::formatState($state, $precision))
            ->extraInputAttributes([
                'maxlength' => static::maxLengthFor($maxDigits, $precision),
            ])
            ->rules(static::rulesFor($maxDigits, $precision))
            ->mutateStateForValidationUsing(fn ($state) => static::normalizeState($state))
            ->dehydrateStateUsing(fn ($state) => static::normalizeState($state));
    }

    /**
     * Preset: uang (maxDigits 9, bilangan bulat): price, amount, total_cost, dll.
     */
    public static function money(string $name): TextInput
    {
        return static::apply($name, maxDigits: 9, precision: 0);
    }

    /**
     * Preset: kuantitas (maxDigits 6, 3 desimal): quantity, quantity_used, dll.
     */
    public static function quantity(string $name): TextInput
    {
        return static::apply($name, maxDigits: 6, precision: 3);
    }

    /**
     * Panjang input maksimum (karakter), termasuk titik ribuan & koma desimal.
     * Hanya dipakai untuk atribut maxlength HTML, BUKAN untuk validasi
     * (validasi memakai rulesFor(), karena max_digits rusak untuk desimal).
     *
     * Contoh: (6,3) → "999.999,999" = 11; (9,0) → "999.999.999" = 11; (6,0) → "999.999" = 7.
     */
    public static function maxLengthFor(int $maxDigits, int $precision): int
    {
        $thousandDots = (int) floor(($maxDigits - 1) / 3);
        $decimalPart = $precision > 0 ? 1 + $precision : 0;

        return $maxDigits + $thousandDots + $decimalPart;
    }

    /**
     * Bangun aturan validasi dari maxDigits & precision.
     * Memakai aturan bawaan Laravel (max + decimal/integer), bukan max_digits,
     * yang rusak untuk nilai desimal (Laravel menghitung panjang string dan
     * menolak karakter non-digit, misalnya titik desimal).
     *
     * @return array<int, string>
     */
    public static function rulesFor(int $maxDigits, int $precision): array
    {
        $maxValue = (10 ** $maxDigits) - ($precision > 0 ? 10 ** -$precision : 1);

        $rules = ['numeric', "max:{$maxValue}"];

        if ($precision > 0) {
            $rules[] = "decimal:0,{$precision}";
        } else {
            $rules[] = 'integer';
        }

        return $rules;
    }

    /**
     * Petakan nilai satuan ke presisi desimal:
     * gram/ml → 0 (hanya bilangan bulat), lainnya (kg/liter/pcs/sachet) → 3.
     */
    public static function precisionForUnit(?string $unit): int
    {
        return in_array($unit, [Unit::Gram->value, Unit::Milliliter->value], true) ? 0 : 3;
    }

    /**
     * Mask Alpine $money dengan format Indonesia:
     * - pemisah ribuan: '.' (otomatis, mis. 15000 → 15.000)
     * - pemisah desimal: ',' (koma)
     * - precision: jumlah digit desimal (0 = bilangan bulat, 3 = maks 3 desimal)
     */
    public static function mask(int $precision): RawJs
    {
        return RawJs::make("\$money(\$input, ',', '.', {$precision})");
    }

    /**
     * Format nilai kanonik dari DB (mis. "0.015", "2500") menjadi tampilan
     * Indonesia (mis. "0,015", "2.500") untuk hidrasi form.
     *
     * Nilai kanonik memakai titik sebagai pemisah desimal, sehingga TIDAK boleh
     * dibersihkan seperti input bermasker. number_format() yang menangani
     * pemisah ribuan dan pembulatan presisi.
     */
    public static function formatState(mixed $state, int $precision): ?string
    {
        if ($state === null || $state === '') {
            return null;
        }

        $number = is_numeric($state) ? (float) $state : static::parseMasked((string) $state);

        return number_format($number, $precision, ',', '.');
    }

    /**
     * Ubah nilai input bermasker Indonesia menjadi angka kanonik untuk
     * validasi numerik & penyimpanan DB.
     *
     * Format Indonesia: titik = pemisah ribuan, koma = pemisah desimal.
     * Contoh: "2.500" → 2500, "0,015" → 0.015, "1" → 1.
     */
    public static function normalizeState(mixed $state): mixed
    {
        if (! is_string($state)) {
            return $state;
        }

        $state = trim($state);

        if ($state === '') {
            return null;
        }

        return static::parseMasked($state);
    }

    /**
     * Parse string format Indonesia menjadi float.
     */
    private static function parseMasked(string $state): float
    {
        return (float) str_replace(',', '.', str_replace('.', '', $state));
    }
}
