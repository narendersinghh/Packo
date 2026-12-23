@php use App\Support\India; $terms = $company->setting('lr_terms'); @endphp
@include('pdf.style')
@foreach (['Consignor copy', 'Consignee copy', 'Transporter copy'] as $n => $copy)
    @if ($n)<pagebreak />@endif
    <p class="r cap">{{ $copy }}</p>
    @include('pdf.head', ['heading' => 'LORRY RECEIPT', 'meta' => ['LR no.' => $lr->number, 'Date' => $lr->issue_date->format('d M Y'), 'Vehicle' => $lr->vehicle_number]])
    <table class="box">
        <tr>@foreach (['consignor' => 'Consignor (sender)', 'consignee' => 'Consignee (receiver)'] as $p => $title)
            <td width="50%"><span class="cap">{{ $title }}</span><br><b>{{ $lr->{$p.'_name'} }}</b><br>{{ $lr->{$p.'_address'} }}<br>{{ $lr->{$p.'_phone'} }}@if ($lr->{$p.'_gstin'})<br><b>GSTIN:</b> {{ $lr->{$p.'_gstin'} }}@endif</td>@endforeach</tr>
        <tr><td><span class="cap">From</span><br><b>{{ $lr->origin }}</b></td><td><span class="cap">To</span><br><b>{{ $lr->destination }}</b></td></tr>
        <tr><td><span class="cap">Driver</span><br>{{ $lr->driver_name ?: '-' }} {{ $lr->driver_phone }}</td><td><span class="cap">Invoice / e-way bill</span><br>{{ $lr->invoice_number ?: '-' }} / {{ $lr->eway_bill ?: 'Not given' }}</td></tr>
    </table>
    <div class="gap"></div>
    <table class="box">
        <tr><th width="14%" class="r">Packages</th><th>Goods</th><th width="18%" class="r">Gross weight</th><th width="20%" class="r">Declared value</th></tr>
        <tr><td class="r">{{ $lr->packages }}</td><td>{{ $lr->goods_description }}</td><td class="r">{{ $lr->gross_weight_kg + 0 }} kg</td><td class="r">{{ $lr->declared_value_paise ? India::money($lr->declared_value_paise) : 'Not declared' }}</td></tr>
    </table>
    <div class="gap"></div>
    <table class="box">
        <tr><td width="34%"><span class="cap">Freight</span><br>{{ $lr->freight_paise ? India::money($lr->freight_paise) : 'As agreed' }}, {{ ['paid' => 'paid', 'to_pay' => 'to pay', 'billed' => 'to be billed'][$lr->freight_terms] }}</td>
            <td width="33%"><span class="cap">Goods carried at</span><br>{{ $lr->risk === 'owner' ? "Owner's risk" : "Carrier's risk" }}</td>
            <td><span class="cap">GST payable by</span><br>{{ $lr->tax_payable_by === 'exempt' ? 'Exempt service' : ucfirst($lr->tax_payable_by) }} {{ $lr->tax_payer_gstin }}</td></tr>
        @if ($lr->demurrage || $lr->remarks)<tr><td colspan="3">@if ($lr->demurrage)<span class="cap">Demurrage</span> {{ $lr->demurrage }}<br>@endif @if ($lr->remarks)<span class="cap">Remarks</span> {{ $lr->remarks }}@endif</td></tr>@endif
    </table>
    @include('pdf.sign', ['terms' => $terms])
    <div class="gap"></div>
    <table><tr><td class="cap">Consignor signature</td><td class="cap r">Received in good condition: consignee signature, date and time</td></tr></table>
@endforeach
