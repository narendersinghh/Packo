@php
    use App\Support\India;
    $brand = $company->name;
    $open = $doc->status === 'sent';
@endphp
@extends('layout', ['brand' => $company->name])
@section('title', 'Quotation '.$doc->label())
@section('body')
<main class="mx-auto max-w-2xl px-4 py-6 sm:py-10">
    <header class="flex flex-wrap items-start justify-between gap-3">
        <div>@if ($logo = App\Support\Brand::logoData($company))<img src="{{ $logo }}" alt="" class="mb-2 h-14 max-w-56 object-contain object-left">@endif
            <p class="text-xl font-bold">{{ $company->name }}</p>
            <p class="text-muted">@if ($company->phone)<a class="link" href="tel:{{ preg_replace('/[^\d+]/', '', $company->phone) }}">{{ $company->phone }}</a>@endif{{ $company->phone && $company->email ? ', ' : '' }}{{ $company->email }}</p></div>
        <a class="btn" href="/q/{{ $token }}/pdf" target="_blank" rel="noopener">Open PDF</a>
    </header>

    @if ($doc->status === 'accepted')
        <p role="status" class="mt-6 rounded-xl bg-good-soft p-4 text-good"><strong>Accepted. Thank you, {{ $doc->customer_name }}.</strong><br>{{ $company->name }} will contact you to confirm the date.@if ($paid)<br>{{ $paid }}@endif</p>
        @if ($due > 0)
            <section class="card mt-4 p-5">
                <h2 class="text-lg font-bold">{{ $invoice ? 'Pay invoice '.$invoice->number : 'Pay the advance' }}</h2>
                <p class="mt-1 text-muted">{{ $invoice ? 'This is the balance still to pay.' : 'The advance confirms your booking.' }} You pay on a secure Razorpay page by UPI, card or bank.</p>
                @error('pay')<p role="alert" class="mt-3 rounded-lg bg-bad-soft px-3 py-2 text-bad">{{ $message }}</p>@enderror
                <a class="btn-primary mt-4 w-full" rel="nofollow" href="/q/{{ $token }}/pay">Pay {{ India::money($due) }}</a>
                <p class="mt-3 text-sm text-muted">Already paid? It can take a few minutes to show here.</p>
            </section>
        @endif
    @elseif ($doc->status === 'rejected')
        <p role="status" class="mt-6 rounded-xl bg-soft p-4">You declined this quotation. Call us if you would like changes.</p>
    @endif

    <section class="card mt-6 p-5">
        <h1 class="text-lg font-bold">Quotation {{ $doc->label() }}</h1>
        <dl class="mt-3 grid gap-x-6 gap-y-2 sm:grid-cols-2">
            <div><dt class="text-sm text-muted">For</dt><dd>{{ $doc->customer_name }}</dd></div>
            <div><dt class="text-sm text-muted">Valid until</dt><dd>{{ $doc->valid_until->format('d M Y') }}</dd></div>
            <div><dt class="text-sm text-muted">From</dt><dd>{{ $doc->moving_from ?: 'To be confirmed' }}</dd></div>
            <div><dt class="text-sm text-muted">To</dt><dd>{{ $doc->moving_to ?: 'To be confirmed' }}</dd></div>
            <div><dt class="text-sm text-muted">Moving date</dt><dd>{{ $doc->move_date?->format('d M Y') ?? 'To be confirmed' }}</dd></div>
            @if ($doc->total_cft > 0)<div><dt class="text-sm text-muted">Volume</dt><dd>{{ $doc->total_cft }} CFT</dd></div>@endif
        </dl>
        <table class="mt-5 w-full">
            <thead><tr class="border-b border-line text-left text-sm text-muted"><th class="py-2 font-medium">Service</th><th class="py-2 text-right font-medium">Amount</th></tr></thead>
            <tbody>
            @foreach ($doc->lines as $line)
                <tr class="border-b border-line"><td class="py-2.5 pr-3">{{ $line->description }}@if ($line->qty != 1)<span class="text-muted"> × {{ $line->qty + 0 }}</span>@endif</td><td class="num py-2.5 text-right">{{ India::money($line->amount_paise) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot>
            @if ($doc->discount_paise)<tr><td class="pt-2">Discount</td><td class="num pt-2 text-right whitespace-nowrap">-{{ India::money($doc->discount_paise) }}</td></tr>@endif
            @if ($doc->cgst_paise)<tr><td class="pt-1">CGST + SGST</td><td class="num pt-1 text-right">{{ India::money($doc->cgst_paise + $doc->sgst_paise) }}</td></tr>@endif
            @if ($doc->igst_paise)<tr><td class="pt-1">IGST</td><td class="num pt-1 text-right">{{ India::money($doc->igst_paise) }}</td></tr>@endif
            @if ($doc->round_off_paise)<tr><td class="pt-1">Round off</td><td class="num pt-1 text-right whitespace-nowrap">{{ India::money($doc->round_off_paise) }}</td></tr>@endif
            <tr class="text-lg font-bold"><td class="pt-3">Total</td><td class="num pt-3 text-right">{{ India::money($doc->total_paise) }}</td></tr>
            @if ($doc->advance_paise)<tr><td class="pt-1 text-muted">Advance to book</td><td class="num pt-1 text-right">{{ India::money($doc->advance_paise) }}</td></tr>@endif
            </tfoot>
        </table>
        @if ($doc->notes)<p class="mt-5 whitespace-pre-line"><strong>Notes:</strong> {{ $doc->notes }}</p>@endif
        @if ($doc->terms)<details class="mt-5"><summary class="link cursor-pointer">Terms and conditions</summary><p class="mt-2 whitespace-pre-line text-muted">{{ $doc->terms }}</p></details>@endif
    </section>

    @if ($open)
        <section class="card mt-4 p-5">
            <h2 class="text-lg font-bold">Accept this quotation</h2>
            @if ($errors->any())<p role="alert" class="mt-3 rounded-lg bg-bad-soft px-3 py-2 text-bad">{{ $errors->first() }}</p>@endif
            <form method="post" action="/q/{{ $token }}/accept" class="mt-4 space-y-4">
                @csrf
                <label class="label">Your full name <input class="input" name="name" value="{{ old('name') }}" required maxlength="100" autocomplete="name"></label>
                <label class="flex items-start gap-2"><input type="checkbox" name="agree" value="1" required class="mt-0.5 size-4 accent-brand"> <span>I accept this quotation and its terms.</span></label>
                <button class="btn-primary w-full">Accept quotation</button>
            </form>
            <details class="mt-5"><summary class="link cursor-pointer">Not interested?</summary>
                <form method="post" action="/q/{{ $token }}/reject" class="mt-3 space-y-3">
                    @csrf
                    <label class="label">Tell us why (optional) <input class="input" name="reason" maxlength="300"></label>
                    <button class="btn w-full">Decline</button>
                </form>
            </details>
        </section>
    @endif
    <footer class="mt-8 flex items-center gap-3 border-t border-line pt-5 text-sm text-muted"><span>Sent with</span> @include('logo')</footer>
</main>
@endsection
