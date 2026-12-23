@php $from = isset($doc) ? $doc->issuer() : App\Support\Seller::of(null); @endphp
<table><tr>
    <td width="62%">
        @if ($logo)<img src="{{ $logo }}" style="max-height: 16mm; max-width: 55mm;"><br>@endif
        <span class="brand">{{ $from['name'] }}</span><br>@if ($from['branch']){{ $from['branch'] }}<br>@endif
        {!! nl2br(e($from['address'])) !!}@if ($from['state_code']), {{ App\Support\India::STATES[$from['state_code']] }}@endif<br>
        {{ collect([$from['phone'], $from['email'], $from['website']])->filter()->join(' | ') }}<br>
        @if ($from['gstin'])<b>GSTIN:</b> {{ $from['gstin'] }} @endif @if ($from['pan']) &nbsp; <b>PAN:</b> {{ $from['pan'] }}@endif
    </td>
    <td class="r"><span class="doc">{{ $heading }}</span><br>@foreach ($meta as $k => $v)<span class="muted">{{ $k }}:</span> <b>{{ $v }}</b><br>@endforeach</td>
</tr></table>
<div class="gap"></div>
