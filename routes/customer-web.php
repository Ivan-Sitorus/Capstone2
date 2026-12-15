<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Customer\CustomerMenuController;
use App\Http\Controllers\Customer\CustomerOrderController;
use App\Http\Controllers\Customer\CustomerPaymentController;
use App\Http\Controllers\ReceiptController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
 * Route web pelanggan. File ini hanya dimuat oleh bootstrap/app.php ketika
 * profile mengaktifkan capability `customer_web` (atau `receipt` untuk struk),
 * lalu setiap group tetap dijaga `profile.capability` sebagai pertahanan
 * berlapis. `feature:customer_web` tetap menjadi kill switch server.
 */
Route::prefix('pelanggan')
    ->middleware(['profile.capability:customer_web', 'feature:customer_web'])
    ->group(function () {
        Route::get('/login', [AuthController::class, 'showCustomerLogin'])->name('customer.login');
        Route::post('/login', [AuthController::class, 'customerLogin'])->name('customer.login.attempt');

        // Titik masuk kanonik hasil pindai QR: /pelanggan?meja=<short_code>.
        Route::get('/', [CustomerMenuController::class, 'showIdentity'])->name('customer.entry');
        // Tautan QR lama tetap dipertahankan sebagai 302 ke URL kanonik di atas.
        Route::get('/identitas', [CustomerMenuController::class, 'redirectLegacyIdentity'])->name('customer.identity');
        Route::get('/menu', [CustomerMenuController::class, 'index'])->name('customer.menu');
        Route::get('/menu/data', [CustomerMenuController::class, 'data'])->name('customer.menu.data');
        Route::get('/menu/snapshot', [CustomerMenuController::class, 'snapshot'])->name('customer.menu.snapshot');
        Route::post('/identitas', [CustomerMenuController::class, 'submitIdentity'])->name('customer.identity.submit');
        Route::get('/keranjang', fn () => Inertia::render('Customer/Cart/Index', []))->name('customer.cart');
        Route::get('/riwayat', [CustomerOrderController::class, 'history'])->name('customer.history');
        Route::get('/tentang', fn () => Inertia::render('Customer/About'))->name('customer.about');

        // Alur pesanan: setiap route yang me-resolve id pesanan harus membuktikan pesanan
        // milik identitas pelanggan yang terikat di sesi.
        Route::middleware('customer.order')->group(function () {
            Route::get('/pesanan/{order}/payment', [CustomerPaymentController::class, 'showChoose'])->name('customer.payment.choose');
            Route::get('/pesanan/{order}/payment/qris', [CustomerPaymentController::class, 'showQrisUpload'])
                ->middleware('feature:qris_proof')
                ->name('customer.payment.qris');
            Route::get('/pesanan/{order}/status', [CustomerOrderController::class, 'showStatus'])->name('customer.order.status');
        });
    });

// Struk (publik, tanpa auth, token kapabilitas yang sulit ditebak). Route ini
// sengaja hanya memakai capability `receipt`, bukan feature `receipt_whatsapp`:
// mematikan link/share WhatsApp tidak boleh mematikan struk digital publik.
Route::get('/struk-pesanan/{order:receipt_token}', [ReceiptController::class, 'showByReceiptToken'])
    ->middleware('profile.capability:receipt')
    ->name('receipt.show-by-token');
