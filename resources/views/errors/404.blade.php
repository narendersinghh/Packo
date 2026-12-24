@extends('layout')
@section('title', 'Page not found')
@section('body')
<main class="mx-auto max-w-sm px-5 py-24 text-center"><div class="mb-8 flex justify-center">@include('logo')</div><h1 class="text-2xl font-bold">Page not found</h1><p class="mt-2 text-muted">The address may be wrong, or the link may have been replaced by a newer one.</p><p class="mt-6 text-sm text-muted">Do you work here? <a class="link" href="/">Open Packo</a></p></main>
@endsection
