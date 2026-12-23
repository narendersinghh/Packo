<?php

namespace App\Connections;

use App\Connections\Concerns\CapturesLeads;
use App\Models\Connection;
use App\Services\LeadCapture;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Lead forms in Google Ads. https://developers.google.com/google-ads/webhook/docs/implementation */
class GoogleAds extends Provider
{
    use CapturesLeads;

    private const COLUMNS = ['FULL_NAME' => 'name', 'EMAIL' => 'email', 'PHONE_NUMBER' => 'phone', 'COMPANY_NAME' => 'company_name', 'STREET_ADDRESS' => 'pickup_address', 'POSTAL_CODE' => 'pickup_pincode', 'CITY' => 'pickup_city', 'REGION' => 'pickup_state',
        'DEPARTURE_CITY' => 'pickup_city', 'DESTINATION_CITY' => 'drop_city', 'DEPARTURE_DATE' => 'move_date'];

    // Used only when the usual one is not on the form.
    private const SPARE = ['PHONE_NUMBER_VERIFIED' => 'phone', 'WORK_PHONE' => 'phone', 'WORK_EMAIL' => 'email'];

    public function label(): string
    {
        return 'Google Ads';
    }

    public function about(): string
    {
        return 'Brings in leads from the lead forms in your Google ads, with the campaign they came from.';
    }

    public function fields(): array
    {
        return ['key' => ['label' => 'Webhook key', 'secret' => true, 'required' => true, 'hint' => 'Make up a long word with letters and digits, and write the same in Google Ads.'], ...$this->sourceField()];
    }

    public function steps(): array
    {
        return ['Make up a key, write it below and save.', 'In Google Ads, open the lead form and find "Export leads from Google Ads", "Other data integration options".', 'Put the address below in "Webhook URL" and your key in "Key".',
            'Press "Send test data". The test then appears on Captured leads.', 'Google sends campaign numbers, not names. Give them names in the Ad report.'];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public function check(Connection $c): void
    {
        if (strlen($c->get('key')) < 12) {
            throw new \RuntimeException('The key is too short. Use at least 12 letters and digits.');
        }
    }

    public function authentic(Request $request, Connection $c): bool
    {
        $key = $request->input('google_key');

        return is_string($key) && $c->get('key') && hash_equals($c->get('key'), $key);
    }

    public function events(Request $request, Connection $c): array
    {
        $lead = LeadCapture::scrub($request->except('google_key'));

        // Every press of "Send test data" has the same lead number and should still be seen.
        return [[$request->boolean('is_test') ? null : ($lead['lead_id'] ?? null), $lead]];
    }

    public function reply(): Response
    {
        return response('{}', 200, ['Content-Type' => 'application/json']);
    }

    protected function read(array $payload, Connection $c): array
    {
        $known = $other = $spare = [];
        foreach ((array) ($payload['user_column_data'] ?? []) as $column) {
            $id = $column['column_id'] ?? '';
            $value = $column['string_value'] ?? '';
            if ($field = self::COLUMNS[$id] ?? null) {
                $known[$field] = $value;
            } elseif ($field = self::SPARE[$id] ?? null) {
                $spare[$field] ??= $value;
            } else {
                $other[$column['column_name'] ?? $id] = $value;
            }
        }
        $id = fn (string $key) => isset($payload[$key]) && (string) $payload[$key] !== '0' ? (string) $payload[$key] : null;

        return [...array_filter(LeadCapture::map($other)), ...$spare, ...$known, 'test' => filter_var($payload['is_test'] ?? false, FILTER_VALIDATE_BOOLEAN), 'campaign_id' => $id('campaign_id'), 'form_id' => $id('form_id'),
            'ad_id' => $id('creative_id') ?? $id('asset_group_id') ?? $id('adgroup_id')];
    }
}
