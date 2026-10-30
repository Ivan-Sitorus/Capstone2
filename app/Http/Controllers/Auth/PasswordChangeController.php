<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Halaman ganti kata sandi wajib. Dipakai kasir dan admin setelah reset oleh
 * admin atau admin:recover.
 */
class PasswordChangeController extends Controller
{
    public function __construct(private readonly PasswordResetService $passwords) {}

    public function show(): View
    {
        return view('auth.change-password');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user() ?? $request->user('admin');

        if (! $user instanceof User) {
            abort(403);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);

        if (! $this->passwords->passwordMatches($user, (string) $validated['current_password'])) {
            return back()->withErrors(['current_password' => 'Kata sandi saat ini salah.']);
        }

        $this->passwords->changeOwnPassword(
            $user,
            (string) $validated['password'],
            $request->session()->getId(),
        );

        $request->session()->regenerate();

        if ($user->role === UserRole::Admin) {
            return redirect('/admin')->with('status', 'Kata sandi berhasil diperbarui.');
        }

        return redirect()->route('kasir.dashboard')->with('status', 'Kata sandi berhasil diperbarui.');
    }
}
