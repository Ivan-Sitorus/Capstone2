<?php

use App\Http\Controllers\Customer\CustomerOrderController;
use App\Http\Controllers\Customer\CustomerPaymentController;
use Illuminate\Support\Facades\Route;

// Penyimpanan pesanan pelanggan (dipanggil via axios dari halaman Cart). `customer.session`
// memulai sesi pada route API ini agar pesanan dapat mengikat identitas
// pelanggan anonim untuk pemeriksaan kepemilikan berikutnya.
Route::post('/pesanan', [CustomerOrderController::class, 'store'])
    ->middleware(['customer.session', 'throttle:60,1', 'customer.origin', 'system.writable'])
    ->name('customer.order.store');

// Pemilihan metode pembayaran. Setiap route yang me-resolve id pesanan harus membuktikan
// bahwa pesanan milik identitas pelanggan yang terikat di sesi.
Route::middleware(['customer.session', 'customer.order', 'throttle:60,1', 'customer.origin', 'system.writable'])->group(function () {
    Route::post('/pesanan/{order}/pay/cash', [CustomerPaymentController::class, 'chooseCash'])->name('customer.payment.cash');
    Route::post('/pesanan/{order}/pay/qris', [CustomerPaymentController::class, 'chooseQris'])->name('customer.payment.qris-init');
    Route::post('/pesanan/{order}/qris-proof', [CustomerPaymentController::class, 'uploadQrisProof'])
        ->middleware('feature:qris_proof')
        ->name('customer.payment.qris-proof');
});
