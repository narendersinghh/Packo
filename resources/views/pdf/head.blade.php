<table><tr>
    <td width="62%">
        @if ($logo)<img src="{{ $logo }}" style="max-height: 16mm; max-width: 55mm;"><br>@endif
        <span class="brand">{{ $company->legal_name ?: $company->name }}</span><br>
        {!! nl2br(e($company->address)) !!}@if ($company->state_code), {{ App\Support\India::STATES[$company->state_code] }}@endif<br>
        {{ collect([$company->phone, $company->email, $company->website])->filter()->join(' | ') }}<br>
        @if ($company->gstin)<b>GSTIN:</b> {{ $company->gstin }} @endif @if ($company->pan) &nbsp; <b>PAN:</b> {{ $company->pan }}@endif
    </td>
    <td class="r"><span class="doc">{{ $heading }}</span><br>@foreach ($meta as $k => $v)<span class="muted">{{ $k }}:</span> <b>{{ $v }}</b><br>@endforeach</td>
</tr></table>
<div class="gap"></div>
