<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Dilempar saat pesanan merujuk menu yang hilang atau sudah tidak aktif
 * pada saat pesanan disimpan di dalam transaksinya.
 */
class MenuUnavailableException extends RuntimeException {}
