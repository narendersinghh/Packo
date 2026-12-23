<?php

namespace App\Connections;

use App\Connections\Concerns\CapturesLeads;
use App\Models\Connection;
use App\Services\LeadCapture;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * JustDial has no public documentation. Its team sets up the address and sends each enquiry in the address itself (GET), with names such as
 * leadid, prefix, name, mobile, phone, email, category, area, city, pincode, dncmobile. POST with the same names works too.
 */
class JustDial extends Provider
{
    use CapturesLeads;

    public function label(): string
    {
        return 'JustDial';
    }

    public function about(): string
    {
        return 'Brings in enquiries from your JustDial listing as they happen.';
    }

    public function fields(): array
    {
        return $this->sourceField();
    }

    public function steps(): array
    {
        return ['Save once to get your address.', 'Send the address to your JustDial account manager and ask them to send every lead to it. You cannot set this up yourself on their website.', 'Ask them for a test lead and look for it on Captured leads.', $this->secretAddress()];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public function usesGet(): bool
    {
        return true;
    }

    public function authentic(Request $request, Connection $c): bool
    {
        return true; // The secret address was checked already. JustDial does not sign its calls.
    }

    public function events(Request $request, Connection $c): array
    {
        $lead = array_change_key_case(LeadCapture::scrub($request->all()));

        // An empty call is only someone trying whether the address works.
        return $lead ? [[$lead['leadid'] ?? null, $lead]] : [];
    }

    public function reply(): Response
    {
        return response('RECEIVED', 200, ['Content-Type' => 'text/plain']);
    }

    protected function read(array $p, Connection $c): array
    {
        $v = fn (string $key) => is_scalar($p[$key] ?? null) ? trim((string) $p[$key]) : '';
        $known = ['leadid', 'prefix', 'name', 'mobile', 'phone', 'email', 'city', 'area', 'pincode', 'company', 'parentid', 'branchpin', 'dncmobile', 'dncphone', 'leadtype'];
        $rest = array_filter(array_diff_key($p, array_flip($known)), is_scalar(...));
        $labels = ['category' => 'Category', 'brancharea' => 'Branch', 'date' => 'Enquiry date', 'time' => 'Enquiry time'];
        $answers = [];
        foreach ($rest as $key => $value) {
            $answers[$labels[$key] ?? ucfirst($key)] = (string) $value;
        }

        return ['name' => trim($v('prefix').' '.$v('name')), 'phone' => $v('mobile') ?: $v('phone'), 'alt_phone' => $v('mobile') ? $v('phone') : '', 'email' => $v('email'), 'company_name' => $v('company'),
            'pickup_address' => $v('area'), 'pickup_city' => $v('city'), 'pickup_pincode' => $v('pincode'), 'form' => $v('leadtype') ? 'Lead type: '.$v('leadtype') : null,
            'answers' => [...$answers, 'Do-not-disturb list' => $v('dncmobile') === '1' || $v('dncphone') === '1' ? 'Yes' : '']];
    }
}
