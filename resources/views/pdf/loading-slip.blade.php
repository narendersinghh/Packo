@php $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d M Y') : 'To be confirmed'; $lead = $job->lead; @endphp
@include('pdf.style')
@include('pdf.head', ['heading' => 'LOADING SLIP', 'meta' => ['Job' => $job->number, 'Loading' => $day($job->loading_date), 'Delivery' => $day($job->delivery_date)]])
<table class="box">
    <tr><td width="50%"><span class="cap">Load from</span><br><b>{{ $lead->name }}</b>, {{ $lead->phone }}<br>{{ $lead->address('pickup') ?: 'Address to be confirmed' }}@if ($lead->pickup_floor !== null)<br>Floor {{ $lead->pickup_floor }}, {{ $lead->pickup_lift ? 'lift' : 'no lift' }}@endif</td>
        <td><span class="cap">Deliver to</span><br>{{ $lead->address('drop') ?: 'Address to be confirmed' }}@if ($lead->drop_floor !== null)<br>Floor {{ $lead->drop_floor }}, {{ $lead->drop_lift ? 'lift' : 'no lift' }}@endif</td></tr>
    @if ($volume > 0 || $job->lrs->isNotEmpty())<tr><td><span class="cap">Volume</span><br>{{ $volume > 0 ? ($volume + 0).' CFT' : '-' }}</td><td><span class="cap">LR number</span><br>{{ $job->lrs->pluck('number')->join(', ') ?: '-' }}</td></tr>@endif
</table>
<div class="gap"></div>
<table class="box">
    <thead><tr><th width="22%">Vehicle</th><th>Type</th><th width="30%">Driver</th><th width="26%">Dates</th></tr></thead>
    @forelse ($plan['vehicles'] as $v)
        <tr><td><b>{{ $v['number'] }}</b></td><td>{{ $v['type'] }}</td><td>{{ $v['driver_name'] ?: '-' }}<br>{{ $v['driver_phone'] }}</td><td>{{ $day($v['from_date']) }}@if ($v['to_date'] !== $v['from_date']) to {{ $day($v['to_date']) }}@endif</td></tr>
    @empty
        <tr><td><b>{{ $job->vehicle_number ?: 'Not decided' }}</b></td><td>-</td><td>{{ $job->driver_name ?: '-' }}<br>{{ $job->driver_phone }}</td><td>{{ $day($job->loading_date) }}</td></tr>
    @endforelse
</table>
<p><b>Crew:</b> {{ collect($plan['crew'])->map(fn ($w) => $w['name'].' ('.$w['role'].')')->join(', ') ?: ($job->crew ?: '-') }}</p>
@if ($job->instructions)<p><b>Instructions:</b> {!! nl2br(e($job->instructions)) !!}</p>@endif
<table class="box">
    <thead><tr><th width="7%">No.</th><th>Goods</th><th width="10%" class="r">Qty</th><th width="24%">Packing or remark</th><th width="12%" class="c">Loaded</th></tr></thead>
    @foreach ($job->packingItems as $p)
        <tr><td>{{ $p->position }}</td><td>{{ $p->contents }}</td><td class="r">{{ $p->qty }}</td><td>{{ collect([$p->material, $p->condition])->filter()->join(', ') }}</td><td class="c">{{ $p->loaded ? 'Yes' : '' }}</td></tr>
    @endforeach
    @foreach ($items as $i => $p)
        <tr><td>{{ $i + 1 }}</td><td>{{ $p->name }} ({{ $p->room }})</td><td class="r">{{ $p->qty }}</td><td>{{ collect([$p->fragile ? 'Fragile' : null, $p->dismantle ? 'Take apart' : null, $p->remarks])->filter()->join(', ') }}</td><td></td></tr>
    @endforeach
    @if ($job->packingItems->isEmpty() && $items->isEmpty())<tr><td colspan="5">No item list yet. Write the goods here while loading.<br><br><br><br><br><br></td></tr>@endif
</table>
<p>Total pieces: <b>{{ $job->packingItems->sum('qty') + $items->sum('qty') ?: '-' }}</b> &nbsp;&nbsp; Loading started: ____________ &nbsp;&nbsp; Loading finished: ____________ &nbsp;&nbsp; Seal number: ____________</p>
<div class="gap"></div><div class="gap"></div>
<table><tr><td class="cap">Customer signature</td><td class="cap c">Supervisor signature</td><td class="cap r">Driver signature</td></tr></table>
