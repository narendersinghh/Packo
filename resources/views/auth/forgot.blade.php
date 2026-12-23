@extends('auth.shell')
@section('title', 'Reset password')
@php($email = ! in_array(config('mail.default'), ['log', 'array'], true) || app()->runningUnitTests())
@section('intro', $email ? 'We will email you a link. Your admin can also make one for you.' : 'Ask your admin for a password link. They can make one on the Team page.')
@section('form')
@if ($email)
<form method="post" action="/forgot-password" class="space-y-4">
    @csrf
    <label class="label">Email <input class="input" type="email" name="email" value="{{ old('email') }}" required autofocus></label>
    <button class="btn-primary w-full">Email me a link</button>
    <a href="/login" class="link block text-center">Back to sign in</a>
</form>
@else
<a href="/login" class="link block text-center">Back to sign in</a>
@endif
@endsection
