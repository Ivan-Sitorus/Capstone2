<?php

namespace App\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Filter halaman data menu pelanggan (`customer.menu.data`).
 *
 * Endpoint ini dipanggil axios dengan Accept JSON, sehingga input tidak valid
 * ditolak sebagai 422, bukan redirect.
 */
class CustomerMenuDataRequest extends FormRequest
{
    public const MAX_SEARCH_LENGTH = 100;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $category = $this->query('category');

        if ($category === 'all' || $category === '') {
            $this->merge(['category' => null]);
        }

        $search = $this->query('search');

        if (is_string($search)) {
            $search = trim($search);
            $this->merge(['search' => $search === '' ? null : $search]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'category' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:'.self::MAX_SEARCH_LENGTH],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function categoryId(): ?int
    {
        $category = $this->validated('category');

        return $category === null ? null : (int) $category;
    }

    public function searchTerm(): string
    {
        $search = $this->validated('search');

        return is_string($search) ? trim($search) : '';
    }

    public function pageNumber(): int
    {
        $page = $this->validated('page');

        return $page === null ? 1 : max(1, (int) $page);
    }
}
