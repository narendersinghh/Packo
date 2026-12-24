@extends('layout')
@section('title', 'Practice')
@section('body')
<main class="mx-auto max-w-5xl space-y-6 p-4">
    <div><h1 class="text-2xl font-semibold">Practice</h1>
        <p class="text-muted">Try WhatsApp, payments, email, lead sources and AI without any accounts. Nothing leaves this computer. <a class="link" href="/">Back to Packo</a></p></div>
    @foreach (['success' => 'bg-good-soft text-good', 'error' => 'bg-bad-soft text-bad'] as $k => $c) @if (session($k))<p role="status" class="rounded-lg p-3 {{ $c }}">{{ session($k) }}</p>@endif @endforeach
    @if ($errors->any())<p role="alert" class="rounded-lg bg-bad-soft p-3 text-bad">{{ $errors->first() }}</p>@endif
    @unless ($ready)
    <form method="post" action="/practice/connect" class="card space-y-3 p-4">@csrf
        <h2 class="font-semibold">Start here</h2><p>This fills the Connections page with practice accounts.</p>
        <button class="btn-primary">Connect practice accounts</button></form>
    @else
    <section id="whatsapp" class="card space-y-3 p-4">
        <h2 class="font-semibold">The customer's WhatsApp</h2>
        <p class="text-muted">Write as a customer. Your team answers in the <a class="link" href="/inbox">Inbox</a>. A number that ends with 0000 acts as someone without WhatsApp.</p>
        {{-- Newest first in the page and turned around on screen, so the box opens at the newest message. --}}
        <div class="flex max-h-96 flex-col-reverse gap-2 overflow-y-auto rounded-lg bg-soft p-3">
            @forelse ($messages as $m)
            @php($mine = $m->direction === 'in')
            <div class="max-w-md rounded-lg p-2 {{ $mine ? 'ml-auto bg-good-soft' : 'mr-auto bg-surface' }}">
                @if ($m->media_path)<p><a class="link" href="/inbox/media/{{ $m->id }}">{{ $m->media_name ?? 'File' }}</a></p>@endif
                <p class="break-words whitespace-pre-line">{!! preg_replace('~https?://[^\s<]+~', '<a class="link" href="$0">$0</a>', e($m->body ?? ($m->media_path ? '' : $m->summary()))) !!}</p>
                @foreach ($mine ? [] : ($m->meta['reply'] ?? array_map(fn ($t) => ['id' => 'template', 'title' => $t], $m->type === 'template' ? $m->meta['buttons'] ?? [] : [])) as $b)
                <form method="post" action="/practice/whatsapp" class="mt-1 inline-block">@csrf<input type="hidden" name="phone" value="{{ $phone }}"><input type="hidden" name="name" value="{{ $name }}"><button class="btn" name="button" value="{{ $b['id'] }}|{{ $b['title'] }}">{{ $b['title'] }}</button></form>
                @endforeach
                <p class="text-xs text-muted">{{ $m->created_at->format('g:i a') }}{{ $mine ? '' : ', '.$m->status }}</p></div>
            @empty<p class="text-muted">No messages with this number yet.</p>@endforelse
        </div>
        <form method="post" action="/practice/whatsapp" class="grid gap-3 sm:grid-cols-2">@csrf
            <label class="label">Customer's name <input class="input" name="name" value="{{ $name }}" required></label>
            <label class="label">Phone number <input class="input" name="phone" value="{{ $phone }}" inputmode="numeric" required></label>
            <label class="label sm:col-span-2">Message <textarea class="input" name="text" rows="2" placeholder="I want to move from Delhi to Pune"></textarea></label>
            <div class="flex flex-wrap gap-2 sm:col-span-2"><button class="btn-primary">Send</button><button class="btn" name="photo" value="1">Send a photo</button><a class="btn" href="/practice?phone={{ $phone }}&at={{ time() }}#whatsapp">Look for answers</a></div>
        </form>
    </section>
    <section id="leads" class="card space-y-3 p-4">
        <h2 class="font-semibold">New enquiries</h2><p class="text-muted">Each button sends a made-up customer. See them on <a class="link" href="/captured">Captured leads</a>.</p>
        <form method="post" action="/practice/lead" class="flex flex-wrap gap-2">@csrf @foreach ($sources as $key => $label)<button class="btn" name="from" value="{{ $key }}">{{ $label }}</button>@endforeach</form>
    </section>
    <section id="mail" class="card space-y-3 p-4">
        <h2 class="font-semibold">Emails that Packo sent</h2>
        @forelse ($mails as $m)<p><a class="link" href="/practice/mail/{{ $m['id'] }}">{{ $m['subject'] }}</a> <span class="text-muted">to {{ $m['to'] }}, {{ $m['at'] }}</span></p>
        @empty<p class="text-muted">None yet. Send a quotation or invoice by email from a lead.</p>@endforelse
    </section>
    <section class="card space-y-2 p-4"><h2 class="font-semibold">Payments</h2><p class="text-muted">Make a payment link on a lead or an invoice and open it. The page has buttons to pay or to fail.</p></section>
    @endunless
</main>
@endsection
