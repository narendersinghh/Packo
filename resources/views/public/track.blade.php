@php
    use App\Models\Claim;
    use App\Support\India;
    $steps = ['booked' => 'Booked', 'packing' => 'Packing your goods', 'loaded' => 'Loaded in the truck', 'in_transit' => 'On the way', 'delivered' => 'Delivered'];
    $status = $move->status === 'closed' ? 'delivered' : $move->status;
    $at = array_search($status, array_keys($steps), true);
    $claimWords = ['new' => 'Received', 'checking' => 'Being checked', 'approved' => 'Approved', 'settled' => 'Paid', 'rejected' => 'Not accepted'];
    $day = fn ($d) => $d?->format('d M Y') ?? 'To be confirmed';
@endphp
@extends('layout', ['brand' => $company->name])
@section('title', 'Your move '.$move->number)
@section('body')
<main class="mx-auto max-w-2xl px-4 py-6 sm:py-10">
    @include('public.company')
    @if (session('told'))<p role="status" class="mt-5 rounded-xl bg-good-soft p-4 text-good">{{ session('told') }}</p>@endif
    @if ($errors->any())<p role="alert" class="mt-5 rounded-xl bg-bad-soft p-4 text-bad">{{ $errors->first() }}</p>@endif

    <section class="card mt-6 p-5">
        <p class="text-muted">{{ $customer }}, job {{ $move->number }}</p>
        @if ($move->status === 'cancelled')
            <h1 class="mt-1 text-xl font-bold">This move was cancelled</h1>
            <p class="mt-2 text-muted">Call us if this is a surprise to you.</p>
        @else
            <h1 class="mt-1 text-xl font-bold">{{ $steps[$status] }}</h1>
            <ol class="mt-4 space-y-3">
                @foreach (array_values($steps) as $i => $label)
                    <li class="flex items-center gap-3 {{ $i <= $at ? 'font-semibold' : 'text-muted' }}" @if ($i === $at) aria-current="step" @endif>
                        <span aria-hidden="true" class="grid size-6 shrink-0 place-items-center rounded-full text-sm {{ $i <= $at ? 'bg-brand text-brand-ink' : 'border border-line' }}">{{ $i <= $at ? '✓' : '' }}</span>
                        <span>{{ $label }}@if ($i === 4 && $move->delivered_at && $i <= $at), {{ $move->delivered_at->format('d M Y') }}@endif<span class="sr-only">{{ $i < $at ? ' (done)' : ($i === $at ? ' (now)' : ' (not yet)') }}</span></span>
                    </li>
                @endforeach
            </ol>
            @if ($move->status === 'in_transit' && ($move->vehicle_number || $move->driver_phone))
                <div class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-soft p-4">
                    @if ($move->vehicle_number)<p><span class="block text-sm text-muted">Vehicle</span><strong>{{ $move->vehicle_number }}</strong></p>@endif
                    @if ($move->driver_phone)<a class="btn-primary min-h-12" href="tel:{{ preg_replace('/[^\d+]/', '', $move->driver_phone) }}">Call the driver</a>@endif
                </div>
            @endif
        @endif
        <dl class="mt-5 grid gap-x-6 gap-y-3 border-t border-line pt-4 sm:grid-cols-2">
            <div><dt class="text-sm text-muted">From</dt><dd>{{ $from ?: 'To be confirmed' }}</dd></div>
            <div><dt class="text-sm text-muted">To</dt><dd>{{ $to ?: 'To be confirmed' }}</dd></div>
            @if ($move->packing_date)<div><dt class="text-sm text-muted">Packing</dt><dd>{{ $day($move->packing_date) }}</dd></div>@endif
            <div><dt class="text-sm text-muted">Loading</dt><dd>{{ $day($move->loading_date) }}</dd></div>
            @unless ($move->delivered_at)<div><dt class="text-sm text-muted">Delivery planned</dt><dd>{{ $day($move->delivery_date) }}</dd></div>@endunless
        </dl>
    </section>

    @if ($cover)
        <section class="card mt-4 p-5" id="risk">
            <h2 class="text-lg font-bold">{{ $cover->kind === 'fov' ? "Carrier's risk (FOV)" : 'Transit insurance' }}</h2>
            <p class="mt-1 text-muted">{{ $cover->kind === 'fov' ? "{$company->name} takes the risk for the values below, for this charge. This is not an insurance policy." : "Insurance for the values below from {$cover->insurer}. The insurance company gives the policy." }}</p>
            <table class="mt-4 w-full">
                <thead><tr class="border-b border-line text-left text-sm text-muted"><th class="py-2 font-medium">Item</th><th class="py-2 text-right font-medium">Declared value</th></tr></thead>
                <tbody>@foreach ($cover->items as $item)<tr class="border-b border-line"><td class="py-2 pr-3">{{ $item['name'] }}@if ($item['qty'] > 1) × {{ $item['qty'] }}@endif</td><td class="num py-2 text-right">{{ India::money($item['paise']) }}</td></tr>@endforeach</tbody>
                <tfoot>
                    <tr><td class="pt-2">Total declared</td><td class="num pt-2 text-right">{{ India::money($cover->declared_paise) }}</td></tr>
                    <tr class="font-bold"><td class="pt-1">Charge, {{ $cover->percent + 0 }}% <span class="font-normal text-muted">(before tax)</span></td><td class="num pt-1 text-right">{{ India::money($cover->charge_paise) }}</td></tr>
                </tfoot>
            </table>
            @if ($cover->terms)<details class="mt-4"><summary class="link">Conditions</summary><p class="mt-2 whitespace-pre-line text-muted">{{ $cover->terms }}</p></details>@endif
            @if ($cover->status === 'waiting')
                <form method="post" action="/track/{{ $token }}/risk" class="mt-5 space-y-4">
                    @csrf
                    <input type="hidden" name="seen" value="{{ $cover->fingerprint() }}">
                    <label class="label">Your full name <input class="input" name="name" required maxlength="100" autocomplete="name"></label>
                    <label class="flex items-start gap-2"><input type="checkbox" name="agree" value="1" class="mt-0.5 size-5 accent-brand"> <span>These items and values are right, and I accept the charge.</span></label>
                    <div class="grid gap-2 sm:grid-cols-2"><button class="btn-primary min-h-12" name="answer" value="accept">Accept</button><button class="btn min-h-12" name="answer" value="decline">I do not want this cover</button></div>
                </form>
            @else
                <p class="mt-4 rounded-lg p-3 {{ $cover->status === 'accepted' ? 'bg-good-soft text-good' : 'bg-soft' }}">{{ $cover->status === 'accepted' ? 'Accepted' : 'Declined' }} by {{ $cover->decided_by }} on {{ $cover->decided_at->format('d M Y') }}.@if ($cover->policy_number) Policy {{ $cover->policy_number }}.@endif</p>
            @endif
        </section>
    @endif

    @if ($money && $money['known'])
        <section class="card mt-4 p-5">
            <h2 class="text-lg font-bold">Payment</h2>
            <p class="num mt-1 text-2xl font-bold">{{ India::money($money['due']) }}</p>
            <p class="text-muted">{{ $money['due'] === 0 ? 'Nothing left to pay.' : ($money['invoiced'] ? 'Amount due' : 'Left to pay, from your quotation') }}</p>
        </section>
    @endif

    @if ($documents)
        <section class="card mt-4 p-5">
            <h2 class="text-lg font-bold">Your documents</h2>
            <ul class="mt-2 divide-y divide-line">@foreach ($documents as $d)<li><a class="link flex min-h-12 items-center justify-between gap-3" href="/track/{{ $token }}/open/{{ $d['kind'] }}/{{ $d['id'] }}" target="_blank" rel="noopener"><span>{{ $d['label'] }}</span><span class="text-sm">Open PDF</span></a></li>@endforeach</ul>
        </section>
    @endif

    @if (in_array($move->status, ['delivered', 'closed'], true))
        <section class="card mt-4 p-5" id="feedback">
            @if (! $feedback)
                <h2 class="text-lg font-bold">How was your move?</h2>
                <form method="post" action="/track/{{ $token }}/feedback" class="mt-3 space-y-4">
                    @csrf
                    <fieldset><legend class="label">Your rating</legend>
                        <div class="mt-2 grid grid-cols-5 gap-2">@foreach (['Very bad', 'Bad', 'Fair', 'Good', 'Very good'] as $n => $word)
                            <label class="btn min-h-16 flex-col gap-0! px-1! has-checked:border-brand has-checked:bg-brand has-checked:text-brand-ink has-focus-visible:outline-2"><input class="sr-only" type="radio" name="rating" value="{{ $n + 1 }}" required><span class="text-lg">{{ $n + 1 }}</span><span class="text-xs font-normal whitespace-normal">{{ $word }}</span></label>@endforeach</div></fieldset>
                    <label class="label">What went well, or what went wrong? (optional) <textarea class="input" name="comment" rows="3" maxlength="2000">{{ old('comment') }}</textarea></label>
                    <button class="btn-primary min-h-12 w-full">Send feedback</button>
                </form>
            @else
                <h2 class="text-lg font-bold">Thank you for your feedback</h2>
                <p class="mt-1 text-muted">You rated this move {{ $feedback->rating }} of 5.@if ($feedback->rating <= 3) We are sorry it was not better. A manager will look at it and contact you.@endif</p>
                {{-- Everyone gets the same link. Google does not allow showing it to happy customers only. --}}
                @if ($reviewUrl)<p class="mt-4">You can also share your experience on Google.</p><a class="btn-primary mt-2 min-h-12 w-full" href="{{ $reviewUrl }}" target="_blank" rel="noopener noreferrer">Write a Google review</a>@endif
            @endif
        </section>
    @endif

    @if ($claims->isNotEmpty() || $canClaim)
        <section class="card mt-4 p-5" id="claims">
            <h2 class="text-lg font-bold">Damaged or missing items</h2>
            @if ($claims->isNotEmpty())<ul class="mt-2 divide-y divide-line">@foreach ($claims as $c)
                <li class="py-3"><p class="flex flex-wrap justify-between gap-2"><strong>{{ $c->number }}</strong><span>{{ $claimWords[$c->status] }}</span></p>
                    <p class="text-muted">{{ collect($c->items)->map(fn ($i) => $i['name'].' ('.strtolower(Claim::PROBLEMS[$i['problem']]).')')->join(', ') }}</p>
                    @if ($c->settled_paise)<p>{{ $c->status === 'settled' ? 'Paid' : 'Approved amount' }}: <span class="num font-semibold">{{ India::money($c->settled_paise) }}</span></p>@endif
                    @if ($c->decision_note)<p>{{ $c->decision_note }}</p>@endif</li>@endforeach</ul>@endif
            @if ($canClaim)
                <details class="mt-3" @if (old('items')) open @endif><summary class="link">Report a damaged or missing item</summary>
                    <form method="post" action="/track/{{ $token }}/claim" enctype="multipart/form-data" class="mt-4 space-y-4" data-once>
                        @csrf
                        <input type="hidden" name="key" value="{{ old('key', Str::uuid()) }}">
                        <label class="label">Your full name <input class="input" name="name" value="{{ old('name') }}" required maxlength="100" autocomplete="name"></label>
                        @for ($n = 0; $n < 5; $n++)
                            @if ($n === 1)<details @if (count(old('items', [])) > 1) open @endif><summary class="link">Add more items</summary><div class="mt-3 space-y-4">@endif
                            <fieldset class="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-3"><legend class="px-1 text-sm text-muted">Item {{ $n + 1 }}</legend>
                                <label class="label">Item <input class="input" name="items[{{ $n }}][name]" value="{{ old("items.{$n}.name") }}" maxlength="160" @required($n === 0)></label>
                                <label class="label">Problem <select class="input" name="items[{{ $n }}][problem]">@foreach (Claim::PROBLEMS as $k => $l)<option value="{{ $k }}" @selected(old("items.{$n}.problem") === $k)>{{ $l }}</option>@endforeach</select></label>
                                <label class="label">Amount you ask (₹) <input class="input" name="items[{{ $n }}][rupees]" value="{{ old("items.{$n}.rupees") }}" inputmode="decimal" maxlength="10"></label>
                            </fieldset>
                            @if ($n === 4)</div></details>@endif
                        @endfor
                        <label class="label">What happened? <textarea class="input" name="details" rows="3" maxlength="3000">{{ old('details') }}</textarea></label>
                        <label class="label">Photos, up to 6 <input class="input" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple data-shrink></label>
                        <button class="btn-primary min-h-12 w-full">Send report</button>
                    </form>
                </details>
            @endif
        </section>
    @endif
    @include('public.mark')
</main>
@vite('resources/js/field.ts')
@endsection
