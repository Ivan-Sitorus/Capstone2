<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\NormalizesEmail;
use App\Http\Controllers\Controller;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

/**
 * Reset kata sandi kasir melalui email. Semua respons permintaan memakai pesan
 * generik agar keberadaan akun tidak dapat dienumerasi.
 */
class PasswordResetController extends Controller
{
    use NormalizesEmail;

    public function __construct(private readonly PasswordResetService $passwords) {}

    public function showForgot(): View
    {
        return view('auth.forgot-password');
    }

    public function sendForgot(Request $request): RedirectResponse
    {
        $email = $this->normalizeEmailInput($request);

        $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $this->passwords->sendCashierLink($email);

        return back()->with('status', 'Jika email terdaftar, tautan reset telah dikirim.');
    }

    public function showReset(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $this->normalizeEmailValue($request->query('email', '')),
        ]);
    }

    public function reset(Request $request): RedirectResponse
    {
        $this->normalizeEmailInput($request);

        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = $this->passwords->resetCashierPassword($credentials);

        if ($status !== Password::PASSWORD_RESET) {
            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Tautan reset tidak valid atau sudah kedaluwarsa.']);
        }

        return redirect()
            ->route('kasir.login')
            ->with('status', 'Kata sandi berhasil diubah. Silakan masuk kembali.');
    }
}
