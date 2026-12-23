@php use App\Models\DeliveryProof; $open = collect($proof->packages)->where('delivered', false); @endphp
@include('pdf.style')
@include('pdf.head', ['heading' => 'DELIVERY PROOF', 'meta' => ['Job' => $job->number, 'Delivered' => $proof->signed_at->format('d M Y'), 'Vehicle' => $job->vehicle_number ?: '-']])
<table class="box">
    <tr><td width="50%"><span class="cap">Customer</span><br><b>{{ $job->lead->name }}</b><br>{{ $job->lead->phone }}</td><td><span class="cap">Delivered to</span><br>{{ $job->lead->address('drop') ?: '-' }}</td></tr>
    <tr><td><span class="cap">Received by</span><br><b>{{ $proof->receiver_name }}</b> ({{ DeliveryProof::RELATIONS[$proof->relation] }})</td>
        <td><span class="cap">Signed</span><br>{{ $proof->signed_at->format('d M Y, g:i A') }}@if ($proof->place)<br>{{ $proof->place }}@endif</td></tr>
    <tr><td colspan="2"><span class="cap">Damaged or missing items</span><br>{!! $proof->remarks ? nl2br(e($proof->remarks)) : 'None noted' !!}</td></tr>
</table>
<div class="gap"></div>
@if ($proof->packages)
    <p><b>{{ count($proof->packages) - $open->count() }}</b> of <b>{{ count($proof->packages) }}</b> packages were ticked as delivered.@if ($open->isNotEmpty()) Not ticked:@endif</p>
    @if ($open->isNotEmpty())<table class="box"><tr><th width="8%">No.</th><th>Contents</th><th width="10%" class="r">Qty</th></tr>@foreach ($open as $p)<tr><td>{{ $p['position'] }}</td><td>{{ $p['contents'] }}</td><td class="r">{{ $p['qty'] }}</td></tr>@endforeach</table>@endif
    <div class="gap"></div>
@endif
<table><tr>
    <td width="55%"><span class="cap">Signature of the receiver</span><br>@if ($signature)<img src="{{ $signature }}" style="width: 80mm; border: 0.2mm solid #b8c4c9;">@else Signed on paper, see the photo.@endif</td>
    <td class="r">For <b>{{ $company->legal_name ?: $company->name }}</b><br>@if ($proof->taken_by)<span class="cap">Taken by {{ $proof->taken_by }}</span>@endif</td>
</tr></table>
@if ($signature && $proof->created_at->diffInMinutes($proof->signed_at, true) > 15)<p class="cap">Time of signing from the phone. Received by the office {{ $proof->created_at->format('d M Y, g:i A') }}.</p>@endif
@if ($photos->isNotEmpty())
    <div class="gap"></div><p class="cap">Photos</p>
    <table>@foreach ($photos->chunk(2) as $row)<tr>@foreach ($row as $src)<td width="50%"><img src="{{ $src }}" style="max-width: 85mm; max-height: 70mm;"></td>@endforeach</tr>@endforeach</table>
@endif
