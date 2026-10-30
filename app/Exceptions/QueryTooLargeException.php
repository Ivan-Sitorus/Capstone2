<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Dilempar saat query melewati batas rentang tanggal, jumlah baris, atau
 * durasi yang diizinkan (config/limits.php).
 *
 * Status default 422 (input terlalu besar); durasi memakai 409 karena
 * permintaan valid tetapi bentrok dengan batas sumber daya server.
 */
class QueryTooLargeException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $statusCode = 422,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Respons HTTP: JSON untuk request API, redirect dengan flash error
     * untuk halaman web agar pengguna melihat saran memperkecil rentang.
     */
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], $this->statusCode);
        }

        return back()->withErrors(['limit' => $this->getMessage()]);
    }
}
