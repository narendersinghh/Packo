@php use App\Support\India; $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d M Y') : '-'; $vendor = $charge->vendor; @endphp
@include('pdf.style')
@include('pdf.head', ['heading' => 'VEHICLE HIRE SLIP', 'meta' => ['Job' => $job->number, 'Date' => $charge->charged_on->format('d M Y'), 'Vehicle' => $row['number']]])
<table class="box">
    <tr><td width="50%"><span class="cap">Hired from</span><br><b>{{ $vendor->name }}</b><br>@if ($vendor->address){{ $vendor->address }}<br>@endif{{ collect([$vendor->contact_name, $vendor->phone])->filter()->join(', ') }}@if ($vendor->gstin)<br><b>GSTIN:</b> {{ $vendor->gstin }}@endif</td>
        <td><span class="cap">Vehicle</span><br><b>{{ $row['number'] }}</b>, {{ $row['type'] }}<br>{{ collect([$vehicle->capacity_cft ? ($vehicle->capacity_cft + 0).' CFT' : null, $vehicle->capacity_kg ? $vehicle->capacity_kg.' kg' : null])->filter()->join(', ') }}<br><span class="cap">Driver</span><br>{{ $row['driver_name'] ?: '-' }} {{ $row['driver_phone'] }}</td></tr>
    <tr><td><span class="cap">From</span><br>{{ $job->lead->address('pickup') ?: '-' }}</td><td><span class="cap">To</span><br>{{ $job->lead->address('drop') ?: '-' }}</td></tr>
    <tr><td><span class="cap">Report for loading on</span><br><b>{{ $day($row['from_date']) }}</b></td><td><span class="cap">Hired until</span><br>{{ $day($row['to_date']) }}</td></tr>
</table>
<div class="gap"></div>
<table><tr>
    <td width="55%"><span class="cap">Hire amount in words</span><br><b>{{ India::words($charge->amount_paise) }}</b></td>
    <td><table class="sum">
        <tr class="total"><td>Hire amount</td><td class="r">{{ India::money($charge->amount_paise) }}</td></tr>
        @if ($account['owed'] !== $charge->amount_paise)<tr><td>Everything owed for this job</td><td class="r">{{ India::money($account['owed']) }}</td></tr>@endif
        <tr><td>Paid so far for this job</td><td class="r">{{ India::money($account['paid']) }}</td></tr>
        <tr><td><b>Balance</b></td><td class="r"><b>{{ India::money(max(0, $account['left'])) }}</b></td></tr>
    </table></td>
</tr></table>
@if ($job->instructions)<p><b>Instructions:</b> {!! nl2br(e($job->instructions)) !!}</p>@endif
@include('pdf.sign')
<div class="gap"></div><div class="gap"></div>
<table><tr><td class="cap">Vehicle owner or driver signature</td></tr></table>
