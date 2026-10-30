<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Cashier\CashierActiveOrdersController;
use App\Http\Controllers\Cashier\CashierDashboardController;
use App\Http\Controllers\Cashier\CashierOrderController;
use App\Http\Controllers\Cashier\CashierOrderCreateController;
use App\Http\Controllers\Cashier\CashierOrderHistoryController;
use App\Http\Controllers\Cashier\CashierPendingCountController;
use App\Http\Controllers\Cashier\CashierReceivableController;
use App\Http\Controllers\Customer\CustomerMenuController;
use App\Http\Controllers\Customer\CustomerOrderController;
use App\Http\Controllers\Customer\CustomerPaymentController;
use App\Http\Controllers\ReceiptController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Autentikasi kasir
Route::get('/kasir/login', [AuthController::class, 'showLogin'])->name('kasir.login');
Route::post('/kasir/login', [AuthController::class, 'login'])->name('kasir.login.attempt');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

// Kasir pages
Route::prefix('kasir')->middleware(['auth:web', 'role:cashier'])->group(function () {
    Route::get('/pesanan-baru', [CashierOrderCreateController::class, 'index'])->name('kasir.order.create');
    Route::post('/pesanan-baru', [CashierOrderCreateController::class, 'store'])
        ->middleware('system.writable')
        ->name('kasir.order.create.store');
    Route::get('/pesanan-aktif', [CashierActiveOrdersController::class, 'index'])->name('kasir.active-orders');
    Route::get('/riwayat-pesanan', [CashierOrderHistoryController::class, 'index'])->name('kasir.order-history');
    Route::get('/piutang', [CashierReceivableController::class, 'index'])->name('kasir.receivables.index');
    Route::post('/piutang/{order}/pembayaran', [CashierReceivableController::class, 'recordPayment'])
        ->middleware('system.writable')
        ->name('kasir.receivables.pay');
    Route::get('/pesanan/{order}', [CashierOrderController::class, 'show'])->name('kasir.order.show');
    Route::patch('/pesanan/{order}/status', [CashierOrderController::class, 'updateStatus'])
        ->middleware('system.writable')
        ->name('kasir.order.update-status');
    Route::patch('/pesanan/{order}/konfirmasi-tunai', [CashierOrderController::class, 'confirmCash'])
        ->middleware('system.writable')
        ->name('kasir.order.confirm-cash');
    Route::patch('/pesanan/{order}/konfirmasi-bayar', [CashierOrderController::class, 'confirmPayment'])
        ->middleware('system.writable')
        ->name('kasir.order.confirm-payment');
    Route::get('/pesanan/{order}/qris/proof', [CashierOrderController::class, 'showQrisProof'])
        ->middleware(['signed', 'feature:qris_proof'])
        ->name('kasir.order.qris.proof');
    // Terima QRIS tetap tersedia tanpa flag bukti: alur QRIS tanpa bukti
    // harus tetap bisa diselesaikan kasir.
    Route::post('/pesanan/{order}/qris/accept', [CashierOrderController::class, 'acceptQrisProof'])
        ->middleware('system.writable')
        ->name('kasir.order.qris.accept');
    Route::post('/pesanan/{order}/qris/reject', [CashierOrderController::class, 'rejectQrisProof'])
        ->middleware(['feature:qris_proof', 'system.writable'])
        ->name('kasir.order.qris.reject');
    Route::post('/pesanan/{order}/whatsapp-link', [CashierOrderController::class, 'whatsappLink'])
        ->middleware('feature:receipt_whatsapp')
        ->name('kasir.order.whatsapp-link');

    Route::get('/dashboard', [CashierDashboardController::class, 'index'])->name('kasir.dashboard');
    Route::patch('/pesanan/{order}/cancel', [CashierOrderController::class, 'cancel'])
        ->middleware('system.writable')
        ->name('kasir.order.cancel');
    Route::get('/profil', [CashierDashboardController::class, 'profile'])->name('kasir.profile');
    Route::get('/tentang', fn () => Inertia::render('Cashier/About'))->name('kasir.about');

    Route::get('/pesanan-menunggu', CashierPendingCountController::class)->name('kasir.pending-count');
});

// Halaman pelanggan (URL berbahasa Indonesia, nama route berbahasa Inggris)
Route::prefix('pelanggan')->middleware('feature:customer_web')->group(function () {
    Route::get('/login', [AuthController::class, 'showCustomerLogin'])->name('customer.login');
    Route::post('/login', [AuthController::class, 'customerLogin'])->name('customer.login.attempt');

    Route::get('/menu', [CustomerMenuController::class, 'index'])->name('customer.menu');
    Route::get('/identitas', [CustomerMenuController::class, 'showIdentity'])->name('customer.identity');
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

// Struk (publik, tanpa auth, token kapabilitas yang sulit ditebak)
Route::get('/struk-pesanan/{order:receipt_token}', [ReceiptController::class, 'showByReceiptToken'])
    ->middleware('feature:receipt_whatsapp')
    ->name('receipt.show-by-token');
