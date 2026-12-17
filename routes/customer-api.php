<?php

use App\Http\Controllers\Customer\CustomerOrderController;
use App\Http\Controllers\Customer\CustomerPaymentController;
use Illuminate\Support\Facades\Route;

/*
 * Route API pelanggan. File ini hanya dimuat oleh bootstrap/app.php ketika
 * profile mengaktifkan capability `customer_api` dan feature `customer_api`
 * tidak dimatikan, sehingga Android tidak mendaftarkan `/api/pesanan*` sama
 * sekali dan semua metode menghasilkan 404.
 *
 * `customer_api` adalah kill switch API yang terpisah dari `customer_web`.
 * Key tersebut belum di-wire di config/features.php pada task ini; begitu
 * di-wire, middleware `feature:customer_api` yang persis ikut dipasang sebagai
 * lapisan kedua di samping `profile.capability`.
 */
$customerApiMiddleware = ['profile.capability:customer_api'];

if (array_key_exists('customer_api', (array) config('features', []))) {
    $customerApiMiddleware[] = 'feature:customer_api';
}

Route::middleware($customerApiMiddleware)->group(function () {
    // Penyimpanan pesanan pelanggan (dipanggil via axios dari halaman Cart). `customer.session`
    // memulai sesi pada route API ini agar pesanan dapat mengikat identitas
    // pelanggan anonim untuk pemeriksaan kepemilikan berikutnya.
    // Limiter `customer-api` memakai meja hasil pindai atau id sesi, bukan IP:
    // dengan TRUSTED_PROXIES kosong di Vercel `$request->ip()` adalah ingress
    // proxy sehingga semua pelanggan berbagi satu bucket.
    Route::post('/pesanan', [CustomerOrderController::class, 'store'])
        ->middleware(['customer.session', 'throttle:customer-api', 'customer.origin', 'system.writable'])
        ->name('customer.order.store');

    // Pemilihan metode pembayaran. Setiap route yang me-resolve id pesanan harus membuktikan
    // bahwa pesanan milik identitas pelanggan yang terikat di sesi.
    Route::middleware(['customer.session', 'customer.order', 'throttle:customer-api', 'customer.origin', 'system.writable'])->group(function () {
        Route::post('/pesanan/{order}/bayar/tunai', [CustomerPaymentController::class, 'chooseCash'])->name('customer.payment.cash');
        Route::post('/pesanan/{order}/bayar/qris', [CustomerPaymentController::class, 'chooseQris'])->name('customer.payment.qris-init');
        Route::post('/pesanan/{order}/bukti-qris', [CustomerPaymentController::class, 'uploadQrisProof'])
            ->middleware('feature:qris_proof')
            ->name('customer.payment.qris-proof');
    });
});
