@extends('auth.layout')

@section('title', 'Pemulihan Akun - MinePOS')

@section('content')
    <h1>Pemulihan akun</h1>
    <p class="subtitle">Gunakan kode pemulihan sekali pakai dari admin jika email tidak tersedia.</p>

    <form method="POST" action="{{ route('kasir.login.recovery.attempt') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email">

        <label for="recovery_code">Kode pemulihan</label>
        <input id="recovery_code" name="recovery_code" type="text" required autocomplete="one-time-code" placeholder="XXXX-XXXX-XXXX">

        <button type="submit">Masuk dengan kode</button>
    </form>

    <div class="links">
        <a href="{{ route('kasir.login') }}">Kembali ke halaman masuk</a>
    </div>
@endsection
