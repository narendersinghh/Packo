@extends('layout')
@section('title', 'Email')
@section('body')
<main class="mx-auto max-w-2xl space-y-4 p-4"><a class="link" href="/practice#mail">Back to Practice</a>
    <article class="card space-y-3 p-4"><h1 class="text-xl font-semibold">{{ $m['subject'] }}</h1><p class="text-muted">From {{ $m['from'] }}<br>To {{ $m['to'] }}</p>
        <p class="whitespace-pre-line break-words">{{ $m['text'] }}</p>
        @foreach ($m['files'] as $i => $f)<p><a class="link" href="/practice/mail/{{ $m['id'] }}/{{ $i }}">{{ $f['name'] }}</a></p>@endforeach</article></main>
@endsection
