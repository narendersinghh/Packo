@php
    use App\Models\Claim;
    use App\Models\DeliveryProof;
    $base = "/crew/{$token}";
    $words = ['booked' => 'Booked', 'packing' => 'Packing', 'loaded' => 'Loaded', 'in_transit' => 'On the way', 'delivered' => 'Delivered'];
    $start = ['packing' => 'Start packing', 'loaded' => 'Goods are loaded', 'in_transit' => 'Truck has left'];
    $items = $move->packingItems;
    $tel = fn ($p) => 'tel:'.preg_replace('/[^\d+]/', '', $p);
    $map = fn ($a) => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($a);
@endphp
@extends('layout', ['brand' => $company->name])
@section('title', 'Job '.$move->number)
@section('body')
<main class="mx-auto max-w-lg px-4 py-5 pb-24" id="crew" data-base="{{ $base }}" data-id="{{ $link->id }}" data-csrf="{{ csrf_token() }}">
    <div class="flex items-start justify-between gap-3">
        <div><p class="text-muted">{{ $company->name }}</p><h1 class="text-xl font-bold">Job {{ $move->number }}</h1></div>
        <form method="post" action="{{ $base }}/out">@csrf<button class="btn">Lock</button></form>
    </div>
    @if ($errors->any())<p role="alert" class="mt-4 rounded-xl bg-bad-soft p-4 text-bad">{{ $errors->first() }}</p>@endif
    <div id="waiting" role="status" aria-live="polite" class="sticky top-2 z-10 mt-3 rounded-xl border border-line bg-warn-soft p-3 text-warn shadow-lg" hidden></div>

    <section class="card mt-4 space-y-4 p-4">
        <div><p class="text-sm text-muted">Customer</p><p class="text-lg font-semibold">{{ $lead->name }}</p><a class="btn mt-2 min-h-12 w-full" href="{{ $tel($lead->phone) }}">Call {{ $lead->phone }}</a></div>
        @foreach (['pickup' => 'Pick up from', 'drop' => 'Deliver to'] as $end => $title)
            @if ($place = $lead->address($end))<div><p class="text-sm text-muted">{{ $title }}@if ($lead->{$end.'_floor'}), floor {{ $lead->{$end.'_floor'} }}@endif{{ $lead->{$end.'_lift'} === null ? '' : ($lead->{$end.'_lift'} ? ', lift' : ', no lift') }}</p><p>{{ $place }}</p><a class="link inline-flex min-h-10 items-center" href="{{ $map($place) }}" target="_blank" rel="noopener noreferrer">Open map</a></div>@endif
        @endforeach
        <dl class="grid grid-cols-2 gap-3">
            @foreach (['Packing' => $move->packing_date, 'Loading' => $move->loading_date, 'Delivery' => $move->delivery_date] as $k => $d)@if ($d)<div><dt class="text-sm text-muted">{{ $k }}</dt><dd>{{ $d->format('d M Y') }}</dd></div>@endif @endforeach
            @if ($move->vehicle_number)<div><dt class="text-sm text-muted">Vehicle</dt><dd>{{ $move->vehicle_number }}</dd></div>@endif
        </dl>
        @if ($move->instructions)<div><p class="text-sm text-muted">Instructions</p><p class="whitespace-pre-line">{{ $move->instructions }}</p></div>@endif
    </section>

    <section class="card mt-4 p-4">
        <h2 class="font-semibold">Status: {{ $words[$move->status] }}</h2>
        @if ($next === 'in_transit' && ($left = $items->where('loaded', false)->count()))<p class="mt-1 text-warn">{{ $left }} {{ $left === 1 ? 'package is' : 'packages are' }} not ticked as loaded.</p>@endif
        @if ($next)<form method="post" action="{{ $base }}/status" class="mt-3" data-send="Status: {{ $words[$next] }}">@csrf<input type="hidden" name="status" value="{{ $next }}"><button class="btn-primary min-h-14 w-full text-lg">{{ $start[$next] }}</button></form>
        @elseif ($move->status === 'in_transit')<p class="mt-1 text-muted">When you unload, take the signature at the bottom of this page.</p>@endif
    </section>

    @if ($items->isNotEmpty())
        <section class="card mt-4 p-4" id="packages">
            <h2 class="font-semibold">Packages</h2>
            <p class="num text-muted"><span data-count="loaded">{{ $items->where('loaded', true)->count() }}</span> loaded and <span data-count="delivered">{{ $items->where('delivered', true)->count() }}</span> delivered, of {{ $items->count() }}</p>
            <form method="post" action="{{ $base }}/packages" data-ticks>@csrf
                <ul class="mt-2 divide-y divide-line">@foreach ($items as $p)
                    <li class="py-3"><p><span class="num text-muted">{{ $p->position }}.</span> {{ $p->contents }}@if ($p->qty > 1) <strong class="num">× {{ $p->qty }}</strong>@endif</p>
                        <div class="mt-2 grid grid-cols-2 gap-2">@foreach (['loaded' => 'Loaded', 'delivered' => 'Delivered'] as $k => $l)
                            <label class="btn min-h-13 has-checked:border-good has-checked:bg-good-soft has-checked:text-good"><input type="hidden" name="items[{{ $p->id }}][{{ $k }}]" value="0"><input type="checkbox" class="size-6 accent-brand" name="items[{{ $p->id }}][{{ $k }}]" value="1" data-tick="{{ $k }}" data-item="{{ $p->id }}" aria-label="{{ $l }}: package {{ $p->position }}, {{ $p->contents }}" @checked($p->$k) @disabled($proof)> {{ $l }}</label>@endforeach</div></li>@endforeach</ul>
                <noscript><button class="btn-primary mt-3 min-h-14 w-full">Save packages</button></noscript>
            </form>
        </section>
    @endif

    <section class="card mt-4 p-4">
        <h2 class="font-semibold">Photos</h2>
        <p class="text-muted">@forelse ($photos->except('paper') as $stage => $n){{ $loop->first ? '' : ', ' }}{{ $stage }} {{ $n }}@empty No photos yet @endforelse</p>
        <form method="post" action="{{ $base }}/photos" enctype="multipart/form-data" class="mt-3 space-y-3" data-photos>@csrf
            <label class="label">What does it show? <select class="input min-h-12" name="stage">@foreach (['packing' => 'Packing', 'loading' => 'Loading', 'transit' => 'On the way', ...($proof ? [] : ['delivery' => 'Delivery'])] as $k => $l)<option value="{{ $k }}" @selected($k === (['booked' => 'packing', 'packing' => 'packing', 'loaded' => 'loading', 'in_transit' => 'delivery'][$move->status] ?? 'transit'))>{{ $l }}</option>@endforeach</select></label>
            <label class="label">Take or choose photos <input class="input min-h-14" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label>
            <noscript><button class="btn-primary min-h-14 w-full">Add photo</button></noscript>
        </form>
    </section>

    <section class="card mt-4 p-4">
        <h2 class="font-semibold">Something damaged or missing?</h2>
        @foreach ($claims as $c)<p class="mt-1 text-muted">{{ $c->number }}: {{ collect($c->items)->pluck('name')->join(', ') }}</p>@endforeach
        <details class="mt-2" data-keep-open><summary class="btn min-h-14 w-full">Report a problem</summary>
            <form method="post" action="{{ $base }}/problem" enctype="multipart/form-data" class="mt-4 space-y-4" data-draft="problem" data-send="Problem" data-after="damage">@csrf
                <input type="hidden" name="key" value="{{ Str::uuid() }}">
                <label class="label">Which item? <input class="input min-h-12" name="name" list="items" required maxlength="160"></label>
                <datalist id="items">@foreach ($items->take(200) as $p)<option value="{{ $p->position }}. {{ $p->contents }}">@endforeach</datalist>
                <fieldset><legend class="label">What is wrong?</legend><div class="mt-2 grid grid-cols-3 gap-2">@foreach (Claim::PROBLEMS as $k => $l)<label class="btn min-h-13 px-2! text-center whitespace-normal! has-checked:border-brand has-checked:bg-brand has-checked:text-brand-ink has-focus-visible:outline-2"><input class="sr-only" type="radio" name="problem" value="{{ $k }}" required>{{ $l === 'Other problem' ? 'Other' : $l }}</label>@endforeach</div></fieldset>
                <label class="label">Note <textarea class="input" name="note" rows="2" maxlength="300"></textarea></label>
                <label class="label">Photos <input class="input min-h-14" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple></label>
                <button class="btn-primary min-h-14 w-full text-lg">Send report</button>
            </form>
        </details>
    </section>

    <section class="card mt-4 p-4" id="proof">
        <h2 class="font-semibold">Delivery signature</h2>
        @if ($proof)
            <p class="mt-1 rounded-lg bg-good-soft p-3 text-good">Signed by {{ $proof->receiver_name }} on {{ $proof->signed_at->format('d M Y, g:i A') }}.</p>
        @elseif (in_array($move->status, ['booked', 'packing'], true))
            <p class="mt-1 text-muted">This opens after the goods are loaded.</p>
        @else
            @if ($items->isNotEmpty())<p class="mt-1 text-muted">First tick every package that is delivered. <strong><span data-count="missing">{{ $items->where('delivered', false)->count() }}</span> not ticked yet.</strong></p>@endif
            <form method="post" action="{{ $base }}/proof" enctype="multipart/form-data" class="mt-4 space-y-4" data-draft="proof" data-send="Delivery signature" data-before="delivery">@csrf
                <input type="hidden" name="key" value="{{ Str::uuid() }}">
                <label class="label">Receiver's full name <input class="input min-h-12" name="receiver_name" required minlength="2" maxlength="100"></label>
                <label class="label">Who is it? <select class="input min-h-12" name="relation" required>@foreach (DeliveryProof::RELATIONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label class="label">Damaged or missing items <textarea class="input" name="remarks" rows="3" maxlength="2000" placeholder="Leave empty if everything is fine"></textarea></label>
                <label class="label">Place (optional) <input class="input min-h-12" name="place" maxlength="200"></label>
                <label class="label">Photos of the delivered goods <input class="input min-h-14" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple></label>
                <div><p class="label" id="sign-label">Receiver signs here</p>
                    <canvas width="900" height="400" role="img" aria-labelledby="sign-label" class="mt-1 block aspect-9/4 w-full touch-none rounded-lg border-2 border-line bg-white" data-sign></canvas>
                    <button type="button" class="btn mt-2 min-h-12" data-clear>Clear signature</button><p class="mt-2 text-bad" role="alert" data-sign-error hidden>The receiver has to sign in the box.</p></div>
                <p class="text-muted">By signing, the receiver confirms the delivery and the remarks above. It cannot be changed later.</p>
                <button class="btn-primary min-h-14 w-full text-lg">Save signature and finish</button>
            </form>
            <noscript><p class="mt-3 text-bad">Signing needs JavaScript. Use another browser or a paper form.</p></noscript>
        @endif
    </section>
    @include('public.mark')
</main>
@vite('resources/js/field.ts')
@endsection
