@php use App\Support\India; @endphp
<table class="box"><tr>
    <td width="50%"><span class="cap">Customer</span><br><b>{{ $doc->customer_name }}</b><br>{!! nl2br(e($doc->customer_address)) !!}<br>{{ $doc->customer_phone }}@if ($doc->customer_gstin)<br><b>GSTIN:</b> {{ $doc->customer_gstin }}@endif</td>
    <td>{!! $right !!}<span class="cap">Place of supply</span><br>{{ India::STATES[$doc->place_of_supply] }} ({{ $doc->place_of_supply }})</td>
</tr></table>
<div class="gap"></div>
