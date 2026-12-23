@extends('layout', ['brand' => $company->name])
@section('title', 'Enter PIN')
@section('body')
<main class="mx-auto max-w-md px-4 py-8">
    @include('public.company')
    <form method="post" action="/crew/{{ $token }}/pin" class="card mt-6 space-y-4 p-5">
        @csrf
        <h1 class="text-lg font-bold">Enter your PIN</h1>
        @error('pin')<p role="alert" class="rounded-lg bg-bad-soft px-3 py-2 text-bad">{{ $message }}</p>@enderror
        <label class="label">4-digit PIN from the office <input class="input min-h-14 text-center text-2xl tracking-widest" name="pin" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" required autocomplete="off" autofocus></label>
        <button class="btn-primary min-h-14 w-full text-lg">Open the job</button>
    </form>
    @include('public.mark')
</main>
@endsection
