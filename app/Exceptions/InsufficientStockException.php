<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Dilempar saat penjualan/pergerakan stok tidak dapat dipenuhi karena satu atau lebih
 * batch bahan baku tidak memiliki stok yang cukup.
 *
 * Mewarisi RuntimeException agar `catch (\RuntimeException)` yang luas tetap
 * bekerja, sementara pemanggil yang peduli bisa menangkap tipe spesifik ini
 * dan memetakannya ke HTTP 409 Conflict, bukan 500.
 */
class InsufficientStockException extends RuntimeException {}
