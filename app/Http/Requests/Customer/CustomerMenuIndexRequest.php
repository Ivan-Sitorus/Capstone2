<?php

namespace App\Http\Requests\Customer;

/**
 * Query halaman Inertia menu pelanggan (`customer.menu`).
 *
 * Nilai query yang rusak disanitasi ke fallback aman alih-alih memicu
 * redirect validasi; URL halaman dengan `page`/`search` aneh tidak boleh
 * berubah menjadi loop redirect.
 */
class CustomerMenuIndexRequest extends CustomerMenuDataRequest
{
    protected function prepareForValidation(): void
    {
        $rawCategory = $this->query('category');
        $category = null;

        if (is_int($rawCategory) || is_string($rawCategory)) {
            $parsedCategory = filter_var($rawCategory, FILTER_VALIDATE_INT);

            if ($parsedCategory !== false && $parsedCategory >= 1) {
                $category = $parsedCategory;
            }
        }

        $rawSearch = $this->query('search');
        $search = is_string($rawSearch) ? trim($rawSearch) : '';

        if (mb_strlen($search) > self::MAX_SEARCH_LENGTH) {
            $search = mb_substr($search, 0, self::MAX_SEARCH_LENGTH);
        }

        $rawPage = $this->query('page');
        $parsedPage = is_int($rawPage) || is_string($rawPage)
            ? filter_var($rawPage, FILTER_VALIDATE_INT)
            : false;
        $page = $parsedPage === false || $parsedPage < 1 ? 1 : $parsedPage;

        $this->merge([
            'category' => $category,
            'search' => $search === '' ? null : $search,
            'page' => $page,
        ]);
    }
}
