@include('pdf.style')
@include('pdf.head', ['heading' => 'QUOTATION', 'meta' => ['No.' => $doc->label(), 'Date' => $doc->issue_date->format('d M Y'), 'Valid until' => $doc->valid_until->format('d M Y')]])
@include('pdf.party', ['right' => '<span class="cap">Moving from</span><br>'.e($doc->moving_from ?: 'To be confirmed').'<br><span class="cap">Moving to</span><br>'.e($doc->moving_to ?: 'To be confirmed').'<br><span class="cap">Date and volume</span><br>'.e($doc->move_date?->format('d M Y') ?? 'To be confirmed').($doc->total_cft > 0 ? ', '.e($doc->total_cft).' CFT' : '').'<br>'])
@include('pdf.lines')
@if ($doc->advance_paise)<p class="r">Advance to confirm the booking: <b>{{ App\Support\India::money($doc->advance_paise) }}</b></p>@endif
@if ($doc->notes)<p><b>Notes:</b> {!! nl2br(e($doc->notes)) !!}</p>@endif
@include('pdf.sign', ['terms' => $doc->terms, 'bank' => true])
@if ($doc->status === 'accepted')<p class="cap">Accepted by {{ $doc->decided_by }} on {{ $doc->decided_at->format('d M Y, g:i A') }}</p>@endif
