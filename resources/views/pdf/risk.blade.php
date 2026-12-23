@php use App\Support\India; $job = $cover->move; $fov = $cover->kind === 'fov'; @endphp
@include('pdf.style')
@include('pdf.head', ['heading' => $fov ? "CARRIER'S RISK (FOV)" : 'INSURANCE DECLARATION', 'meta' => ['Job' => $job->number, 'Date' => $cover->created_at->format('d M Y'), 'Vehicle' => $job->vehicle_number ?: '-']])
<table class="box"><tr>
    <td width="50%"><span class="cap">Customer</span><br><b>{{ $job->lead->name }}</b><br>{{ $job->lead->phone }}</td>
    <td><span class="cap">From</span> {{ $job->lead->address('pickup') ?: '-' }}<br><span class="cap">To</span> {{ $job->lead->address('drop') ?: '-' }}</td>
</tr></table>
<div class="gap"></div>
@if ($fov)
    <p><b>This is not an insurance policy.</b> {{ $company->legal_name ?: $company->name }} carries the risk itself, up to the values declared below, for the charge shown.</p>
@else
    <table class="box"><tr><td width="40%"><span class="cap">Insurance company</span><br><b>{{ $cover->insurer }}</b></td><td width="35%"><span class="cap">Policy or certificate number</span><br><b>{{ $cover->policy_number ?: 'Not issued yet' }}</b></td><td><span class="cap">Policy date</span><br>{{ $cover->policy_date?->format('d M Y') ?? '-' }}</td></tr></table>
    <p>The insurance company gives the cover and decides claims under its policy. This page is the customer's declaration. It is not the policy.</p>
@endif
<table class="box">
    <tr><th width="8%">No.</th><th>Item</th><th width="10%" class="r">Qty</th><th width="24%" class="r">Declared value</th></tr>
    @foreach ($cover->items as $n => $i)<tr><td>{{ $n + 1 }}</td><td>{{ $i['name'] }}</td><td class="r">{{ $i['qty'] }}</td><td class="r">{{ India::money($i['paise']) }}</td></tr>@endforeach
    <tr><td colspan="3" class="r"><b>Total declared</b></td><td class="r"><b>{{ India::money($cover->declared_paise) }}</b></td></tr>
    <tr><td colspan="3" class="r">{{ $fov ? 'Risk charge' : 'Insurance charge' }} at {{ $cover->percent + 0 }}%, before tax</td><td class="r"><b>{{ India::money($cover->charge_paise) }}</b></td></tr>
</table>
@if ($cover->terms)<div class="gap"></div><p class="terms"><b>Conditions</b><br>{!! nl2br(e($cover->terms)) !!}</p>@endif
<div class="gap"></div>
<table><tr>
    <td width="60%">@if ($cover->status === 'accepted')Accepted by <b>{{ $cover->decided_by }}</b> on {{ $cover->decided_at->format($cover->decided_how === 'link' ? 'd M Y, g:i A' : 'd M Y') }}{{ $cover->decided_how === 'link' ? ', on the private link' : ', on paper' }}.
        @else I declare that the items and values above are right, and I accept the charge.<br><br><br><br><span class="cap">Name, signature and date of the customer</span>@endif</td>
    <td class="r">For <b>{{ $company->legal_name ?: $company->name }}</b><br><br><br><br><span class="cap">Authorised signatory</span></td>
</tr></table>
