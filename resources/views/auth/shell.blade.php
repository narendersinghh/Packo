@extends('layout')
@section('body')
<main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-5 py-10">
    <p class="mb-8 flex items-center gap-2.5 text-xl font-bold"><img src="/icon.svg" alt="" width="34" height="34"> Packo</p>
    <h1 class="text-2xl font-bold">@yield('title')</h1>
    <p class="mt-1 mb-6 text-muted">@yield('intro')</p>
    @if (session('status'))<p role="status" class="mb-4 rounded-lg bg-good-soft px-3 py-2 text-good">{{ session('status') }}</p>@endif
    @if ($errors->any())<p role="alert" class="mb-4 rounded-lg bg-bad-soft px-3 py-2 text-bad">{{ $errors->first() }}</p>@endif
    @yield('form')
</main>
@endsection
