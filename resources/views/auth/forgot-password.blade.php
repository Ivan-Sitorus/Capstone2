@extends('auth.layout')

@section('title', 'Lupa Kata Sandi - MinePOS')

@section('content')
    <h1>Lupa kata sandi</h1>
    <p class="subtitle">Masukkan email akun kasir. Tautan reset berlaku 60 menit dan hanya dapat dipakai sekali.</p>

    <form method="POST" action="{{ route('kasir.forgot.send') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email">

        <button type="submit">Kirim tautan reset</button>
    </form>

    <div class="links">
        <a href="{{ route('kasir.login') }}">Kembali ke halaman masuk</a>
    </div>
@endsection
