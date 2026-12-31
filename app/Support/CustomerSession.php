<?php

namespace App\Support;

use App\Models\CafeTable;
use App\Models\Order;

/**
 * Identitas pelanggan anonim yang terikat ke sesi Laravel.
 *
 * Alur pelanggan tidak memiliki autentikasi sesungguhnya: form identitas
 * dan endpoint pembuatan pesanan mengikat nama/telepon yang dikirim ke
 * sesi, dan setiap pesanan yang dibuat sesi tersebut dicatat. Setiap
 * baca/tulis sisi pelanggan kemudian diotorisasi terhadap state sesi ini agar
 * satu sesi browser tidak pernah bisa membaca atau mengubah pesanan pelanggan lain.
 *
 * Pencocokan telepon adalah kontrol identitas; daftar id pesanan yang dicatat
 * adalah kontrol kepemilikan yang presisi dan juga mencakup pesanan tanpa
 * telepon. Keduanya berada di sesi sisi server, yang tidak dapat dipalsukan klien.
 */
final class CustomerSession
{
    public const PHONE_KEY = 'customer_phone';

    public const NAME_KEY = 'customer_name';

    public const ORDERS_KEY = 'customer_orders';

    public const TABLE_KEY = 'customer_table_id';

    public const DISCOUNT_KEY = 'customer_discount_access';

    /**
     * Ikat identitas pelanggan yang dikirim ke sesi saat ini.
     *
     * Nilai kosong tidak pernah menimpa identitas yang sudah terikat, sehingga
     * pengiriman tanpa telepon berikutnya tidak dapat diam-diam memperluas akses.
     */
    public static function bind(?string $name, ?string $phone): void
    {
        $phone = self::normalize($phone);
        $name = is_string($name) ? trim($name) : '';

        if ($phone !== null) {
            session([self::PHONE_KEY => $phone]);
        }

        if ($name !== '') {
            session([self::NAME_KEY => $name]);
        }
    }

    /**
     * Apakah sesi ini sudah memiliki identitas lengkap (nama dan telepon valid).
     *
     * Telepon yang tidak lolos format kanonik (10–15 digit angka) tidak
     * dianggap identitas, sehingga sesi lama/rusak dirender ulang sebagai form
     * identitas alih-alih memicu redirect bolak-balik dengan validasi klien.
     */
    public static function hasIdentity(): bool
    {
        return self::name() !== null && self::isValidPhone(self::phone());
    }

    /**
     * Format telepon kanonik: 10–15 digit angka setelah trim.
     */
    public static function isValidPhone(?string $phone): bool
    {
        if ($phone === null) {
            return false;
        }

        return preg_match('/^[0-9]{10,15}$/', trim($phone)) === 1;
    }

    /**
     * Ikat hak akses diskon yang sudah diverifikasi server ke sesi.
     */
    public static function bindDiscountAccess(bool $access): void
    {
        session([self::DISCOUNT_KEY => $access]);
    }

    /**
     * Hak akses diskon dari sesi, atau null bila belum pernah diikat.
     *
     * Sengaja tidak memakai default false agar pemanggil dapat membedakan
     * "belum diatur" dari "secara eksplisit tanpa akses".
     */
    public static function discountAccess(): ?bool
    {
        $access = session(self::DISCOUNT_KEY);

        return is_bool($access) ? $access : null;
    }

    /**
     * Ikat meja hasil pindai ke sesi. Pembuatan pesanan membaca meja
     * dari sini, bukan dari id numerik yang dikirim klien.
     */
    public static function bindTable(CafeTable $table): void
    {
        session([self::TABLE_KEY => $table->getKey()]);
    }

    public static function table(): ?CafeTable
    {
        $id = session(self::TABLE_KEY);

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return null;
        }

        return CafeTable::find((int) $id);
    }

    /**
     * Catat bahwa sesi ini membuat pesanan yang diberikan.
     */
    public static function rememberOrder(Order $order): void
    {
        $owned = array_map('strval', (array) session(self::ORDERS_KEY, []));
        $id = (string) $order->getKey();

        if (! in_array($id, $owned, true)) {
            $owned[] = $id;
        }

        session([self::ORDERS_KEY => array_values($owned)]);
    }

    /**
     * Id pesanan yang termasuk milik sesi ini, dalam bentuk integer.
     *
     * @return list<int>
     */
    public static function rememberedOrderIds(): array
    {
        $ids = [];

        foreach ((array) session(self::ORDERS_KEY, []) as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Hapus satu pesanan yang sudah tidak relevan dari daftar milik sesi,
     * tanpa menyentuh pesanan lain yang pernah dibuat sesi ini.
     */
    public static function forgetOrder(int|Order $order): void
    {
        $id = (string) ($order instanceof Order ? $order->getKey() : $order);
        $owned = array_map('strval', (array) session(self::ORDERS_KEY, []));

        session([
            self::ORDERS_KEY => array_values(array_filter(
                $owned,
                static fn (string $ownedId): bool => $ownedId !== $id,
            )),
        ]);
    }

    public static function phone(): ?string
    {
        return self::normalize(session(self::PHONE_KEY));
    }

    public static function name(): ?string
    {
        $name = session(self::NAME_KEY);

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Tentukan apakah sesi saat ini memiliki pesanan yang diberikan.
     *
     * Kepemilikan benar bila pesanan dibuat di sesi ini, atau bila sesi dan
     * pesanan membawa nomor telepon non-kosong yang sama (dibandingkan dalam
     * waktu konstan). Dua pesanan tanpa telepon tidak pernah cocok satu sama lain.
     */
    public static function owns(Order $order): bool
    {
        $owned = array_map('strval', (array) session(self::ORDERS_KEY, []));

        if (in_array((string) $order->getKey(), $owned, true)) {
            return true;
        }

        $phone = self::phone();
        $orderPhone = $order->phone;

        return $phone !== null
            && is_string($orderPhone)
            && $orderPhone !== ''
            && hash_equals($phone, $orderPhone);
    }

    private static function normalize(mixed $phone): ?string
    {
        if (! is_string($phone)) {
            return null;
        }

        $phone = trim($phone);

        return $phone === '' ? null : $phone;
    }
}
