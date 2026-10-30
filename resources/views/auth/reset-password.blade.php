@extends('auth.layout')

@section('title', 'Reset Kata Sandi - MinePOS')

@section('content')
    <h1>Atur ulang kata sandi</h1>
    <p class="subtitle">Pilih kata sandi baru minimal 8 karakter.</p>

    <form method="POST" action="{{ route('kasir.reset.submit') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required autocomplete="email">

        <label for="password">Kata sandi baru</label>
        <input id="password" name="password" type="password" required autocomplete="new-password">

        <label for="password_confirmation">Ulangi kata sandi baru</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">

        <button type="submit">Simpan kata sandi</button>
    </form>

    <div class="links">
        <a href="{{ route('kasir.login') }}">Kembali ke halaman masuk</a>
    </div>
@endsection
