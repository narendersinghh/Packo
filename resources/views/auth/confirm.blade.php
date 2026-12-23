@extends('auth.shell')
@section('title', 'Confirm it is you')
@section('intro', 'Type your password to continue.')
@section('form')
<form method="post" action="/user/confirm-password" class="space-y-4">
    @csrf
    <label class="label">Password <input class="input" type="password" name="password" required autofocus autocomplete="current-password"></label>
    <button class="btn-primary w-full">Continue</button>
</form>
@endsection
