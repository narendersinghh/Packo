@extends('auth.shell')
@section('title', 'Sign in')
@section('intro', 'Use your work email and password.')
@section('form')
<form method="post" action="/login" class="space-y-4">
    @csrf
    <label class="label">Email <input class="input" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"></label>
    <label class="label">Password <input class="input" type="password" name="password" required autocomplete="current-password"></label>
    <label class="flex items-center gap-2"><input type="checkbox" name="remember" class="size-4 accent-brand"> Keep me signed in on this device</label>
    <button class="btn-primary w-full">Sign in</button>
    <a href="/forgot-password" class="link block text-center">Forgot your password?</a>
</form>
@endsection
