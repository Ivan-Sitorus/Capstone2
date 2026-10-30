<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Allowlist ukuran halaman (`per_page`) untuk daftar interaktif.
 *
 * Nilai `per_page` berasal dari query string dan tidak boleh langsung
 * diteruskan ke paginate()/limit(): hanya opsi di config yang diterima,
 * selain itu jatuh ke ukuran default sehingga query tetap terbatas.
 */
final class PageSize
{
    public const PARAMETER = 'per_page';

    /**
     * Dipakai bila config opsi kosong/rusak agar allowlist tidak hilang.
     *
     * @var list<int>
     */
    private const MENU_FALLBACK_OPTIONS = [30, 40, 50];

    /**
     * Opsi ukuran halaman katalog menu yang diizinkan, terurut menaik.
     *
     * @return list<int>
     */
    public static function menuOptions(): array
    {
        $configured = config('limits.menu_per_page_options', self::MENU_FALLBACK_OPTIONS);
        $options = [];

        foreach (is_array($configured) ? $configured : [] as $option) {
            $size = filter_var($option, FILTER_VALIDATE_INT);

            if ($size !== false && $size > 0) {
                $options[$size] = $size;
            }
        }

        if ($options === []) {
            return self::MENU_FALLBACK_OPTIONS;
        }

        sort($options);

        return array_values($options);
    }

    /**
     * Ukuran halaman default; nilainya selalu berada di dalam allowlist.
     */
    public static function menuDefault(): int
    {
        $default = filter_var(config('limits.menu_per_page', 30), FILTER_VALIDATE_INT);
        $options = self::menuOptions();

        return $default !== false && in_array($default, $options, true)
            ? $default
            : $options[0];
    }

    /**
     * Resolve ukuran halaman yang diminta terhadap allowlist.
     *
     * Nilai yang tidak ada di allowlist (termasuk null, array, atau string
     * non-numerik) tidak pernah dikembalikan; hasilnya selalu opsi valid.
     */
    public static function menu(mixed $requested): int
    {
        $size = filter_var($requested, FILTER_VALIDATE_INT);
        $options = self::menuOptions();

        return $size !== false && in_array($size, $options, true)
            ? $size
            : self::menuDefault();
    }

    /**
     * Ambil `per_page` dari request lalu resolusi terhadap allowlist.
     */
    public static function menuFromRequest(Request $request): int
    {
        return self::menu($request->input(self::PARAMETER));
    }

    /**
     * Aturan validasi yang menolak ukuran halaman di luar allowlist.
     *
     * @return list<mixed>
     */
    public static function menuRules(): array
    {
        return ['nullable', 'integer', Rule::in(self::menuOptions())];
    }
}
