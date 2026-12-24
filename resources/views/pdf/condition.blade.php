@php
    use App\Models\ConditionReport as R;
    $stages = ['pickup' => 'At pickup', 'delivery' => 'At delivery'];
@endphp
@include('pdf.style')
<style>.tight td { padding: 1.1mm 2mm; }</style>
@include('pdf.head', ['heading' => 'CONDITION REPORT', 'meta' => ['Job' => $job->number, 'Pickup' => $report->pickup_at?->format('d M Y, g:i A') ?? 'Not done', 'Delivery' => $report->delivery_at?->format('d M Y, g:i A') ?? 'Not done']])
<table class="box"><tr>
    <td width="50%"><span class="cap">Customer</span><br><b>{{ $job->lead->name }}</b>, {{ $job->lead->phone }}<br>{{ $job->lead->address('pickup') }}<br>to {{ $job->lead->address('drop') ?: '-' }}</td>
    <td><span class="cap">{{ $report->kind === 'car' ? 'Car' : 'Bike' }}</span><br><b>{{ $report->model }}</b><br>{{ collect([$report->reg_number, $report->colour])->filter()->join(', ') }}</td>
</tr></table>
<div class="gap"></div>
<table class="box tight">
    <thead><tr><th>Checked</th><th width="28%">At pickup</th><th width="28%">At delivery</th></tr></thead>
    <tr><td>Odometer</td>@foreach ($stages as $s => $l)<td>{{ $report->$s ? $report->$s['odometer'].' km' : '' }}</td>@endforeach</tr>
    <tr><td>Fuel</td>@foreach ($stages as $s => $l)<td>{{ $report->$s ? R::FUEL[$report->$s['fuel']] : '' }}</td>@endforeach</tr>
    @foreach (R::CHECKLIST[$report->kind] as $key => $label)
        <tr><td>{{ $label }}</td><td>{{ $report->pickup ? R::STATES[$report->pickup['checks'][$key] ?? 'ok'] : '' }}</td>
            <td>@if ($report->delivery)@if (in_array($key, $worse, true))<b>{{ R::STATES[$report->delivery['checks'][$key]] }} (new)</b>@else{{ R::STATES[$report->delivery['checks'][$key] ?? 'ok'] }}@endif @endif</td></tr>
    @endforeach
</table>
@foreach ($stages as $s => $l)
    @if ($report->$s['damage'] ?? null)<p><b>Damage notes {{ strtolower($l) }}:</b> {!! nl2br(e($report->$s['damage'])) !!}</p>@endif
@endforeach
<div class="gap"></div><div class="gap"></div>
<table><tr>@foreach ($stages as $s => $l)<td width="50%"><span class="cap">{{ $l }}: customer signature</span><br>{{ $report->$s['person'] ?? '' }}<br><br><br></td>@endforeach</tr>
    <tr>@foreach ($stages as $s => $l)<td><span class="cap">{{ $l }}: company signature</span><br><br></td>@endforeach</tr></table>
@foreach ($stages as $s => $l)
    @if (($pictures[$s] ?? collect())->isNotEmpty())
        <pagebreak />
        <p class="b">Photos {{ strtolower($l) }}</p>
        <table>@foreach ($pictures[$s]->chunk(2) as $pair)<tr>@foreach ($pair as $src)<td width="50%" style="padding: 2mm;"><img src="{{ $src }}" style="max-width: 86mm; max-height: 74mm;"></td>@endforeach @if ($pair->count() === 1)<td></td>@endif</tr>@endforeach</table>
    @endif
@endforeach
