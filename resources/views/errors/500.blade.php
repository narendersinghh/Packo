@extends('layout')
@section('title', 'Something went wrong')
@section('body')
<main class="mx-auto max-w-sm px-5 py-24 text-center"><div class="mb-8 flex justify-center">@include('logo')</div><h1 class="text-2xl font-bold">Something went wrong</h1><p class="mt-2 text-muted">It has been recorded so that it can be fixed. Please try again.</p><p class="mt-6 text-sm text-muted">Do you work here? <a class="link" href="/">Open Packo</a></p></main>
@endsection
