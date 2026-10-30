<?php

namespace App\Services\Orders;

/**
 * Filter immutable untuk daftar pesanan aktif kasir.
 *
 * Nilai kosong dinormalisasi menjadi null agar tidak ada klausa SQL tambahan.
 * `status` hanya mempersempit daftar; hitungan tab sengaja mengabaikannya
 * supaya setiap tab tetap menampilkan jumlahnya sendiri.
 *
 * Side effects: none.
 * Caller: CashierActiveOrdersController.
 */
final readonly class ActiveOrderFilters
{
    /** @var list<string> */
    public const STATUSES = ['all', 'pending', 'processing', 'unpaid'];

    public function __construct(
        public ?string $search = null,
        public ?string $date = null,
        public ?string $method = null,
        public ?string $status = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input): self
    {
        $normalize = static function (mixed $value): ?string {
            if (! is_string($value)) {
                return null;
            }

            $value = trim($value);

            return $value === '' ? null : $value;
        };

        $status = $normalize($input['status'] ?? null);

        return new self(
            search: $normalize($input['search'] ?? null),
            date: $normalize($input['date'] ?? null),
            method: $normalize($input['method'] ?? null),
            status: in_array($status, self::STATUSES, true) && $status !== 'all' ? $status : null,
        );
    }

    /**
     * @return array{search: ?string, date: ?string, method: ?string, status: ?string}
     */
    public function toArray(): array
    {
        return [
            'search' => $this->search,
            'date' => $this->date,
            'method' => $this->method,
            'status' => $this->status,
        ];
    }

    /**
     * Salinan tanpa filter tab, dipakai saat menghitung semua tab.
     */
    public function withoutStatus(): self
    {
        return new self($this->search, $this->date, $this->method);
    }
}
