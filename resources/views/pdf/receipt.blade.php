@php use App\Support\India; $refund = $payment->kind === 'refund'; @endphp
@include('pdf.style')
@include('pdf.head', ['heading' => $refund ? 'REFUND VOUCHER' : 'MONEY RECEIPT', 'meta' => ['No.' => $payment->number, 'Date' => $payment->received_on->format('d M Y')]])
<table class="box">
    <tr><td width="35%" class="muted">{{ $refund ? 'Paid to' : 'Received from' }}</td><td><b>{{ $payment->lead->name }}</b>, {{ $payment->lead->phone }}</td></tr>
    <tr><td class="muted">Amount</td><td><b>{{ India::money($payment->amount_paise) }}</b><br>{{ India::words($payment->amount_paise) }}</td></tr>
    <tr><td class="muted">Paid by</td><td>{{ ['cash' => 'Cash', 'upi' => 'UPI', 'bank' => 'Bank transfer', 'card' => 'Card', 'cheque' => 'Cheque'][$payment->mode] }} {{ $payment->reference }}</td></tr>
    <tr><td class="muted">For</td><td>@forelse ($payment->allocations as $a)Invoice {{ $a->invoice->number }}: {{ India::money($a->amount_paise) }}<br>@empty{{ $refund ? 'Refund of advance' : 'Booking advance' }}@endforelse</td></tr>
    @if ($payment->notes)<tr><td class="muted">Notes</td><td>{{ $payment->notes }}</td></tr>@endif
</table>
@include('pdf.sign')
