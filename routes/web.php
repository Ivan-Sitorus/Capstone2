<?php

use App\Enums\Capability;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordChangeController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RecoveryLoginController;
use App\Http\Controllers\Cashier\CashierActiveOrdersController;
use App\Http\Controllers\Cashier\CashierDashboardController;
use App\Http\Controllers\Cashier\CashierOrderController;
use App\Http\Controllers\Cashier\CashierOrderCreateController;
use App\Http\Controllers\Cashier\CashierOrderHistoryController;
use App\Http\Controllers\Cashier\CashierPendingCountController;
use App\Http\Controllers\Cashier\CashierReceivableController;
use App\Profiles\ProfileManager;
use App\Support\AndroidBootstrap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

$profiles = app(ProfileManager::class);
$isAndroid = $profiles->isAndroid();

// Autentikasi kasir hanya terdaftar pada profil server (vps/vercel). Android
// v1 memakai auto-login owner (D8), jadi route login, reset, recovery, logout,
// dan ganti sandi tidak didaftarkan sama sekali. Path lama menjadi 404 dan
// tidak pernah menyajikan halaman login/recovery.
if ($profiles->can(Capability::Auth)) {
    Route::get('/kasir/login', [AuthController::class, 'showLogin'])->name('kasir.login');
    // Limiter `login` memakai email ternormalisasi + guard. Controller tetap
    // menghitung kegagalan dengan kunci internalnya, tetapi route limiter
    // adalah batas pertama sehingga percobaan dari IP ingress yang sama tidak
    // pernah menjadi bucket global.
    Route::post('/kasir/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('kasir.login.attempt');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

    // Pemulihan kata sandi kasir. Respons permintaan selalu generik agar tidak
    // membocorkan email mana yang terdaftar. Throttle dikunci per email
    // ternormalisasi, bukan per IP: di Vercel `$request->ip()` adalah alamat
    // ingress proxy saat TRUSTED_PROXIES kosong, sehingga bucket IP akan
    // mengunci pemulihan untuk semua pengguna sekaligus.
    Route::get('/kasir/lupa-sandi', [PasswordResetController::class, 'showForgot'])->name('kasir.forgot');
    Route::post('/kasir/lupa-sandi', [PasswordResetController::class, 'sendForgot'])
        ->middleware('throttle:password-recovery')
        ->name('kasir.forgot.send');
    Route::get('/kasir/reset-sandi/{token}', [PasswordResetController::class, 'showReset'])->name('kasir.reset.form');
    Route::post('/kasir/reset-sandi', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:password-recovery')
        ->name('kasir.reset.submit');

    // Login dengan kode pemulihan sekali pakai (offline/LAN). Limiter `login`
    // memakai email + guard, bukan IP (lihat AppServiceProvider).
    Route::get('/kasir/pemulihan', [RecoveryLoginController::class, 'show'])->name('kasir.login.recovery');
    Route::post('/kasir/pemulihan', [RecoveryLoginController::class, 'login'])
        ->middleware('throttle:login')
        ->name('kasir.login.recovery.attempt');

    // Wajib ganti kata sandi setelah reset admin. Mendukung guard web dan admin.
    // Android tidak mendaftarkan route ini: owner tidak punya UI ganti sandi.
    // Limiter `password-change` dikunci per user id, bukan IP.
    Route::get('/ubah-sandi', [PasswordChangeController::class, 'show'])
        ->middleware('auth:web,admin')
        ->name('password.change');
    Route::post('/ubah-sandi', [PasswordChangeController::class, 'update'])
        ->middleware(['auth:web,admin', 'throttle:password-change'])
        ->name('password.change.update');
}

// Android v1 memakai auto-login owner (D8) dan tidak punya halaman login.
// Tombol keluar di UI tetap memanggil route('logout'); route aman ini tidak
// menghapus sesi owner karena logout bukan batas keamanan dan request
// berikutnya akan auto-login kembali. Respons hanya kembali ke dashboard.
if ($isAndroid) {
    // Jalur pendarat Android. NativePHP membaca NATIVEPHP_START_URL dari .env
    // perangkat; build yang tidak membawa nilai itu memakai "/" dan sebelumnya
    // berakhir di 404 karena route pelanggan tidak terdaftar di profil ini.
    // Route ini adalah jaring pengaman yang selalu mengarah ke dashboard.
    Route::get('/', function () {
        AndroidBootstrap::ensure();

        return redirect()->route('kasir.dashboard');
    })->name('android.landing');

    Route::match(['get', 'post'], '/logout', function () {
        return redirect()
            ->route('kasir.dashboard')
            ->with('error', 'Logout tidak tersedia di perangkat Android; sesi pemilik tetap aktif.');
    })->name('logout');

    // Tujuan redirect bila auto-login owner gagal. Halaman status ini tidak
    // mendaftarkan form/tautan login dan tidak pernah menyajikan halaman login.
    Route::get('/kasir/autentikasi-tidak-tersedia', function (Request $request) {
        $message = 'Sesi pemilik perangkat Android tidak tersedia. Periksa database perangkat atau konfigurasi pemilik.';

        return $request->expectsJson()
            ? response()->json(['message' => $message], 503)
            : response($message, 503);
    })->name('kasir.auth-unavailable');
}

// Android owner adalah admin. Middleware `role:cashier` akan menolaknya dan
// mengarahkan ke `kasir.login` yang sudah tidak terdaftar; karena itu Android
// mengizinkan admin pada route kasir. `password.changed` juga dilewati agar
// owner tidak pernah diarahkan ke halaman ganti sandi yang tidak ada (D8).
$cashierMiddleware = $isAndroid
    ? ['auth:web', 'role:admin,cashier', AndroidBootstrap::class]
    : ['auth:web', 'role:cashier', 'password.changed'];

// Kasir pages
Route::prefix('kasir')->middleware($cashierMiddleware)->group(function () {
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
    Route::get('/pesanan/{order}/qris/bukti', [CashierOrderController::class, 'showQrisProof'])
        // Tanda tangan relatif: Vercel meneruskan request https sebagai http
        // ke container karena TRUSTED_PROXIES kosong, sehingga validasi
        // absolut (skema+host) selalu gagal. Path, query, dan expiry tetap
        // ditandatangani.
        ->middleware(['signed:relative', 'feature:qris_proof'])
        ->name('kasir.order.qris.proof');
    // Terima QRIS tetap tersedia tanpa flag bukti: alur QRIS tanpa bukti
    // harus tetap bisa diselesaikan kasir.
    Route::post('/pesanan/{order}/qris/terima', [CashierOrderController::class, 'acceptQrisProof'])
        ->middleware('system.writable')
        ->name('kasir.order.qris.accept');
    Route::post('/pesanan/{order}/qris/tolak', [CashierOrderController::class, 'rejectQrisProof'])
        ->middleware(['feature:qris_proof', 'system.writable'])
        ->name('kasir.order.qris.reject');
    Route::post('/pesanan/{order}/whatsapp-link', [CashierOrderController::class, 'whatsappLink'])
        ->middleware('feature:receipt_whatsapp')
        ->name('kasir.order.whatsapp-link');

    Route::get('/dasbor', [CashierDashboardController::class, 'index'])->name('kasir.dashboard');
    Route::patch('/pesanan/{order}/batal', [CashierOrderController::class, 'cancel'])
        ->middleware('system.writable')
        ->name('kasir.order.cancel');
    Route::get('/profil', [CashierDashboardController::class, 'profile'])->name('kasir.profile');
    Route::get('/tentang', fn () => Inertia::render('Cashier/About'))->name('kasir.about');

    Route::get('/pesanan-menunggu', CashierPendingCountController::class)->name('kasir.pending-count');
});
