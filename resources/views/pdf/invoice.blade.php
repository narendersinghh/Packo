@php
    use App\Support\India;
    $credit = $doc->type === 'credit_note';
    $taxed = $doc->cgst_paise + $doc->sgst_paise + $doc->igst_paise > 0 || $doc->lines->contains('tax_mode', 'reverse');
    $meta = ['No.' => $doc->number ?? 'Not issued', 'Date' => $doc->issue_date->format('d M Y')];
    if ($credit) { $meta['Against invoice'] = $doc->original->number; $meta['Invoice date'] = $doc->original->issue_date->format('d M Y'); }
    elseif ($doc->due_date) { $meta['Due'] = $doc->due_date->format('d M Y'); }
@endphp
@include('pdf.style')
@include('pdf.head', ['heading' => $credit ? 'CREDIT NOTE' : ($doc->issuer()['gstin'] ? ($taxed ? 'TAX INVOICE' : 'BILL OF SUPPLY') : 'INVOICE'), 'meta' => $meta])
@include('pdf.party', ['right' => $doc->move ? '<span class="cap">Job</span><br>'.e($doc->move->number).'<br>' : ''])
@include('pdf.lines')
@unless ($credit)
    <p class="r">Received: {{ India::money((int) $doc->allocations()->sum('amount_paise')) }} &nbsp; @if ($credited = $doc->creditedPaise())Credited: {{ India::money($credited) }} &nbsp; @endif<b>Balance: {{ India::money($doc->status === 'draft' ? $doc->total_paise : max(0, $doc->balance_paise)) }}</b></p>
@endunless
@if ($doc->reason)<p><b>Reason:</b> {{ $doc->reason }}</p>@endif
<p class="cap">Tax payable under reverse charge: {{ $doc->lines->contains('tax_mode', 'reverse') ? 'Yes' : 'No' }}</p>
@include('pdf.sign', ['terms' => $doc->terms, 'bank' => ! $credit])
