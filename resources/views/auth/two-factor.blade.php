@extends('auth.shell')
@section('title', 'Two-step login')
@section('intro', 'Enter the 6-digit code from your authenticator app.')
@section('form')
<form method="post" action="/two-factor-challenge" class="space-y-4">
    @csrf
    <label class="label">Code <input class="input" name="code" inputmode="numeric" autocomplete="one-time-code" autofocus></label>
    <button class="btn-primary w-full">Continue</button>
</form>
<details class="mt-6">
    <summary class="link cursor-pointer">Lost your phone? Use a recovery code</summary>
    <form method="post" action="/two-factor-challenge" class="mt-3 space-y-4">
        @csrf
        <label class="label">Recovery code <input class="input" name="recovery_code" autocomplete="off"></label>
        <button class="btn w-full">Use recovery code</button>
    </form>
</details>
@endsection
