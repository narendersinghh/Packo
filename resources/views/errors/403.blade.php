@extends('layout')
@section('title', 'No access')
@section('body')
<main class="mx-auto max-w-sm px-5 py-24 text-center"><div class="mb-8 flex justify-center">@include('logo')</div><h1 class="text-2xl font-bold">No access</h1><p class="mt-2 text-muted">You do not have permission to open this page.</p><p class="mt-6 text-sm text-muted">Do you work here? <a class="link" href="/">Open Packo</a></p></main>
@endsection
