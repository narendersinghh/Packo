@extends('layout', ['brand' => $company->name])
@section('title', $title)
@section('body')
<main class="mx-auto max-w-md px-4 py-8">
    @include('public.company')
    <h1 class="mt-10 text-2xl font-bold">{{ $title }}</h1>
    <p class="mt-2 text-muted">{{ $text }}</p>
    @include('public.mark')
</main>
@endsection
