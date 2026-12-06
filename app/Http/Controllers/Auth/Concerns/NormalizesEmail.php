<?php

namespace App\Http\Controllers\Auth\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Normalisasi email pada jalur Auth sebelum validasi, lookup, dan penyimpanan.
 *
 * Unique index `lower(email)` dan mutator model bukan tanggung jawab lane ini;
 * keduanya diserahkan ke kontrak schema L-SCHEMA (P2-04/P2-11).
 */
trait NormalizesEmail
{
    protected function normalizeEmailValue(mixed $value): string
    {
        return is_string($value) ? Str::lower(trim($value)) : '';
    }

    protected function normalizeEmailInput(Request $request): string
    {
        $email = $this->normalizeEmailValue($request->input('email'));

        $request->merge(['email' => $email]);

        return $email;
    }
}
