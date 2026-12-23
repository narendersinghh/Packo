@extends('auth.shell')
@section('title', 'Choose a password')
@section('intro', 'Use at least 12 characters with letters and numbers.')
@section('form')
<form method="post" action="/reset-password" class="space-y-4">
    @csrf
    <input type="hidden" name="token" value="{{ $request->route('token') }}">
    <label class="label">Email <input class="input" type="email" name="email" value="{{ old('email', $request->query('email')) }}" required autocomplete="username"></label>
    <label class="label">New password <input class="input" type="password" name="password" required minlength="12" autocomplete="new-password"></label>
    <label class="label">Type it again <input class="input" type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>
    <button class="btn-primary w-full">Save password</button>
</form>
@endsection
