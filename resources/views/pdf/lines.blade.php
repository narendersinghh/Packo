@php use App\Support\India; @endphp
<table class="box">
    <thead><tr><th width="6%">No.</th><th>Description</th><th width="10%">SAC</th><th width="9%" class="r">Qty</th><th width="14%" class="r">Rate</th><th width="9%" class="r">GST</th><th width="16%" class="r">Amount</th></tr></thead>
    @foreach ($doc->lines as $i => $line)
        <tr><td>{{ $i + 1 }}</td><td>{{ $line->description }}</td><td>{{ $line->sac }}</td><td class="r">{{ $line->qty + 0 }} {{ $line->unit }}</td><td class="r">{{ India::money($line->rate_paise) }}</td>
            <td class="r">{{ ['forward' => ($line->tax_rate + 0).'%', 'reverse' => 'RCM', 'exempt' => 'Exempt'][$line->tax_mode] }}</td><td class="r">{{ India::money($line->amount_paise) }}</td></tr>
    @endforeach
</table>
<div class="gap"></div>
<table><tr>
    <td width="55%">
        <span class="cap">Amount in words</span><br><b>{{ India::words($doc->total_paise) }}</b><br><br>
        @foreach ($doc->lines->pluck('tax_note')->filter()->unique() as $note)<span class="cap">{{ $note }}</span><br>@endforeach
    </td>
    <td><table class="sum">
        <tr><td>Subtotal</td><td class="r">{{ India::money($doc->subtotal_paise) }}</td></tr>
        @if ($doc->discount_paise)<tr><td>Discount</td><td class="r">-{{ India::money($doc->discount_paise) }}</td></tr>@endif
        <tr><td>Taxable value</td><td class="r">{{ India::money($doc->taxable_paise) }}</td></tr>
        @if ($doc->cgst_paise)<tr><td>CGST</td><td class="r">{{ India::money($doc->cgst_paise) }}</td></tr><tr><td>SGST</td><td class="r">{{ India::money($doc->sgst_paise) }}</td></tr>@endif
        @if ($doc->igst_paise)<tr><td>IGST</td><td class="r">{{ India::money($doc->igst_paise) }}</td></tr>@endif
        @if ($doc->round_off_paise)<tr><td>Round off</td><td class="r">{{ India::money($doc->round_off_paise) }}</td></tr>@endif
        <tr class="total"><td>Total</td><td class="r">{{ India::money($doc->total_paise) }}</td></tr>
        {{ $slot ?? '' }}
    </table></td>
</tr></table>
