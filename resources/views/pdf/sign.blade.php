<div class="gap"></div>
<table><tr>
    <td width="60%" class="terms">@if ($terms ?? null)<b>Terms</b><br>{!! nl2br(e($terms)) !!}@endif
        @if (($bank ?? false) && $company->bank_details)<br><br><b>Bank details</b><br>@foreach (['holder' => 'Name', 'bank' => 'Bank', 'account' => 'Account', 'ifsc' => 'IFSC', 'upi' => 'UPI'] as $k => $l)@if ($company->bank_details[$k] ?? null){{ $l }}: {{ $company->bank_details[$k] }}<br>@endif @endforeach @endif
    </td>
    <td class="r">For <b>{{ $company->legal_name ?: $company->name }}</b><br><br><br><br><span class="cap">Authorised signatory</span></td>
</tr></table>
