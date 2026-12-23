@php($company = App\Support\Brand::onlyCompany())
@extends('layout')
@section('body')
<main class="mx-auto flex min-h-dvh max-w-sm flex-col justify-center px-5 py-10">
    <div class="mb-8">@include('logo')
        @if ($company)
            <p class="mt-3 inline-flex max-w-full items-center gap-2.5 rounded-lg border border-line bg-surface px-2.5 py-1.5 font-semibold">
                @if ($logo = App\Support\Brand::logoData($company))<img src="{{ $logo }}" alt="" class="h-8 max-w-24 object-contain">@endif
                <span class="min-w-0 break-words">{{ $company->name }}</span></p>
        @endif
    </div>
    <h1 class="text-2xl font-bold">@yield('title')</h1>
    <p class="mt-1 mb-6 text-muted">@yield('intro')</p>
    @if (session('status'))<p role="status" class="mb-4 rounded-lg bg-good-soft px-3 py-2 text-good">{{ session('status') }}</p>@endif
    @if ($errors->any())<p role="alert" class="mb-4 rounded-lg bg-bad-soft px-3 py-2 text-bad">{{ $errors->first() }}</p>@endif
    @yield('form')
</main>
@endsection
