<?php

namespace App\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Snapshot menu berdasarkan ID untuk kartu terlihat dan item keranjang.
 *
 * Menerima array (`ids[]=...`) maupun daftar dipisah koma (`ids=1,2,3`).
 * Maksimal 200 ID unik per request; klien memecah daftar yang lebih panjang.
 */
class CustomerMenuSnapshotRequest extends FormRequest
{
    public const MAX_IDS = 200;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $ids = $this->query('ids');

        if (is_string($ids)) {
            $ids = $ids === '' ? [] : array_map('trim', explode(',', $ids));
        }

        if (is_array($ids)) {
            $this->merge(['ids' => array_values($ids)]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_IDS],
            'ids.*' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @return list<int>
     */
    public function menuIds(): array
    {
        /** @var array<int, int|string> $ids */
        $ids = $this->validated('ids');

        return array_map('intval', $ids);
    }
}
