<?php

namespace App\Connections;

use App\Connections\Concerns\CapturesLeads;
use App\Models\Connection;
use App\Services\LeadCapture;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Lead ads on Facebook and Instagram. Meta sends only the lead's number; the answers are fetched with it.
 * https://developers.facebook.com/docs/marketing-api/guides/lead-ads/retrieving/
 */
class MetaLeads extends Provider
{
    use CapturesLeads;

    private const URL = 'https://graph.facebook.com/v27.0/';

    public function label(): string
    {
        return 'Facebook and Instagram leads';
    }

    public function about(): string
    {
        return 'Brings in leads from the forms in your Facebook and Instagram ads, with the campaign and ad they came from.';
    }

    protected function sourceName(): string
    {
        return 'Facebook / Instagram';
    }

    public function fields(): array
    {
        return ['page_id' => ['label' => 'Facebook Page ID', 'required' => true, 'hint' => 'Only digits. It is in the Page settings, under Page transparency.'],
            'page_token' => ['label' => 'Page access token', 'secret' => true, 'required' => true, 'hint' => 'Use one that does not expire, from a system user in Meta Business settings.'],
            'app_secret' => ['label' => 'App secret', 'secret' => true, 'required' => true, 'hint' => 'In your Meta app, under App settings, Basic. It proves that calls come from Meta.'],
            'verify_token' => ['label' => 'Verify token', 'required' => true, 'hint' => 'Make up any word and write the same in Meta.'], ...$this->sourceField()];
    }

    public function steps(): array
    {
        return ['Make a Meta app of the type Business and link it to your verified business.', 'Give its system user the permissions leads_retrieval, pages_manage_metadata, pages_show_list, pages_read_engagement and ads_management.',
            'Fill in the details below and save. Packo then asks Meta to send the leads of your Page.', 'In the Meta app, open Webhooks, choose Page, paste the address and your verify token, and subscribe to "leadgen".', 'Send a test lead with the Lead Ads Testing Tool and look for it on Captured leads.'];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public function check(Connection $c): void
    {
        if (! ctype_digit((string) $c->get('page_id'))) {
            throw new \RuntimeException('The Page ID has only digits.');
        }
        $this->ask($c, 'post', $c->get('page_id').'/subscribed_apps', ['subscribed_fields' => 'leadgen']);
    }

    public function challenge(Request $request, Connection $c): Response
    {
        $token = $request->query('hub_verify_token');
        $good = $request->query('hub_mode') === 'subscribe' && is_string($token) && $c->get('verify_token') && hash_equals($c->get('verify_token'), $token);

        return $good ? response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']) : response('', 403);
    }

    public function authentic(Request $request, Connection $c): bool
    {
        return $c->get('app_secret') && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $c->get('app_secret')), (string) $request->header('X-Hub-Signature-256'));
    }

    public function events(Request $request, Connection $c): array
    {
        $events = [];
        foreach ((array) $request->input('entry') as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? '') === 'leadgen' && ! empty($change['value']['leadgen_id'])) {
                    $events[] = [$change['value']['leadgen_id'], $change['value']];
                }
            }
        }

        return $events;
    }

    protected function read(array $payload, Connection $c): array
    {
        $id = (string) $payload['leadgen_id'];
        if (! ctype_digit($id)) {
            throw new \RuntimeException('Meta sent a lead number that is not right.');
        }
        $lead = $this->ask($c, 'get', $id, ['fields' => 'created_time,id,ad_id,form_id,field_data']);
        $c->worked();
        $pairs = [];
        foreach ((array) ($lead['field_data'] ?? []) as $f) {
            $pairs[$f['name'] ?? ''] = $f['values'] ?? '';
        }
        $adId = $lead['ad_id'] ?? $payload['ad_id'] ?? null;
        $formId = $lead['form_id'] ?? $payload['form_id'] ?? null;
        $ad = $this->names($c, $adId, 'name,campaign{id,name}');

        return [...LeadCapture::map($pairs), 'test' => str_contains(json_encode($pairs), '<test lead'), 'ad_id' => $adId, 'ad' => $ad['name'] ?? null, 'campaign_id' => $ad['campaign']['id'] ?? null, 'campaign' => $ad['campaign']['name'] ?? null,
            'form_id' => $formId, 'form' => $this->names($c, $formId, 'name')['name'] ?? null];
    }

    /** The name of an ad or form. The lead matters more than the name, so a refusal here is not an error. */
    private function names(Connection $c, mixed $id, string $fields): array
    {
        if (! $id || ! ctype_digit((string) $id)) {
            return [];
        }
        $key = "meta-names:{$c->id}:{$id}";
        try {
            return Cache::get($key) ?? tap($this->ask($c, 'get', (string) $id, ['fields' => $fields]), fn ($names) => Cache::put($key, $names, now()->addHours(6)));
        } catch (\RuntimeException) {
            return [];
        }
    }

    private function ask(Connection $c, string $method, string $path, array $data): array
    {
        $token = (string) $c->get('page_token');
        try {
            $answer = Http::withToken($token)->timeout(15)->acceptJson()->{$method}(self::URL.$path, $data + ['appsecret_proof' => hash_hmac('sha256', $token, (string) $c->get('app_secret'))]);
        } catch (ConnectionException) {
            throw new \RuntimeException('Meta did not answer. Packo tries again by itself.');
        }
        if ($answer->successful()) {
            return (array) $answer->json();
        }
        $message = match ((int) $answer->json('error.code')) {
            190 => 'Meta does not accept the Page access token. It may have expired. Make a new one and save it in Connections.',
            10, 200 => 'The Page access token may not read leads. Give it the permission leads_retrieval, and check Leads access in Meta Business settings.',
            default => 'Meta answered: '.mb_substr((string) ($answer->json('error.message') ?? 'code '.$answer->status()), 0, 250),
        };
        if ((int) $answer->json('error.code') === 190) {
            $c->failed($message);
        }
        throw new \RuntimeException($message);
    }
}
