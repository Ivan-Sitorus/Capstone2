@extends('auth.layout')

@section('title', 'Ganti Kata Sandi - MinePOS')

@section('content')
    <h1>Ganti kata sandi</h1>
    <p class="subtitle">Kata sandi sementara dari admin harus diganti sebelum melanjutkan.</p>

    <form method="POST" action="{{ route('password.change.update') }}">
        @csrf

        <label for="current_password">Kata sandi saat ini</label>
        <input id="current_password" name="current_password" type="password" required autocomplete="current-password" autofocus>

        <label for="password">Kata sandi baru</label>
        <input id="password" name="password" type="password" required autocomplete="new-password">

        <label for="password_confirmation">Ulangi kata sandi baru</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">

        <button type="submit">Simpan kata sandi baru</button>
    </form>
@endsection
