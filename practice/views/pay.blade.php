@extends('layout')
@section('title', 'Practice payment')
@section('body')
<main class="mx-auto max-w-md space-y-4 p-4"><div class="card space-y-4 p-6 text-center">
    <p class="text-muted">Practice payment page. No real money.</p><h1 class="text-xl font-semibold">{{ $link['description'] ?? 'Payment' }}</h1>
    <p class="num text-3xl font-semibold">{{ App\Support\India::money($link['amount']) }}</p>
    @if (session('error'))<p role="alert" class="rounded-lg bg-bad-soft p-3 text-bad">{{ session('error') }}</p>@endif
    @if ($link['status'] === 'created')
    <form method="post" class="space-y-2">@csrf<button class="btn-primary w-full" name="do" value="pay">Pay</button><button class="btn w-full" name="do" value="fail">Let the payment fail</button></form>
    @else<p role="status" class="rounded-lg bg-soft p-3">This link is {{ $link['status'] }}.</p>@endif
</div></main>
@endsection
