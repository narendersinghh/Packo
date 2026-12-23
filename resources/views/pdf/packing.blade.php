@include('pdf.style')
@include('pdf.head', ['heading' => 'PACKING LIST', 'meta' => ['Job' => $job->number, 'Loading' => $job->loading_date?->format('d M Y') ?? 'To be confirmed', 'Vehicle' => $job->vehicle_number ?: '-']])
<p><b>{{ $job->lead->name }}</b>, {{ $job->lead->phone }}<br>From: {{ $job->lead->address('pickup') }}<br>To: {{ $job->lead->address('drop') }}</p>
<table class="box">
    <thead><tr><th width="7%">No.</th><th>Contents</th><th width="8%" class="r">Qty</th><th width="17%">Packing</th><th width="17%">Condition</th><th width="9%" class="c">Loaded</th><th width="13%" class="c">Delivered</th></tr></thead>
    @foreach ($job->packingItems as $p)
        <tr><td>{{ $p->position }}</td><td>{{ $p->contents }}</td><td class="r">{{ $p->qty }}</td><td>{{ $p->material }}</td><td>{{ $p->condition }}</td><td class="c">{{ $p->loaded ? 'Yes' : '' }}</td><td class="c">{{ $p->delivered ? 'Yes' : '' }}</td></tr>
    @endforeach
</table>
<p>Total packages: <b>{{ $job->packingItems->sum('qty') }}</b></p>
<div class="gap"></div><div class="gap"></div>
<table><tr><td class="cap">Customer signature at pickup</td><td class="cap c">Crew signature</td><td class="cap r">Customer signature at delivery</td></tr></table>
