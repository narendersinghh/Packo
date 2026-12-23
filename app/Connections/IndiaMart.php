<?php

namespace App\Connections;

use App\Connections\Concerns\CapturesLeads;
use App\Jobs\HandleHookEvent;
use App\Models\Connection;
use App\Models\HookEvent;
use App\Services\LeadCapture;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * IndiaMART can send leads (Push API) and can be asked for them (Pull API). Both use the same lead number, so using both adds nothing twice.
 * https://help.indiamart.com/knowledge-base/lms-crm-integration-v2
 */
class IndiaMart extends Provider
{
    use CapturesLeads;

    private const URL = 'https://mapi.indiamart.com/wservce/crm/crmListing/v2/';

    private const TYPES = ['W' => 'Direct enquiry', 'B' => 'Buy lead', 'P' => 'Phone call', 'BIZ' => 'Catalogue view', 'WA' => 'WhatsApp enquiry'];

    public function label(): string
    {
        return 'IndiaMART';
    }

    public function about(): string
    {
        return 'Brings in enquiries, buy leads and calls from your IndiaMART account.';
    }

    public function fields(): array
    {
        return ['pull_key' => ['label' => 'Pull API key', 'secret' => true, 'hint' => 'Optional. With it, Packo also asks IndiaMART every 10 minutes, so nothing is missed.'], ...$this->sourceField()];
    }

    public function steps(): array
    {
        return ['Save once to get your address.', 'Sign in at seller.indiamart.com and open Lead Manager. In the menu with three dots, under Import/Export Leads, choose Push API.',
            'Choose "Other" as the CRM, write Packo, and paste the address as the webhook listener URL. Confirm with the code sent to your phone.', 'Optional: in the same menu choose Pull API, make a key and write it below.', $this->secretAddress()];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public function check(Connection $c): void
    {
        if ($c->get('pull_key')) {
            $this->pull($c);
        }
    }

    public function authentic(Request $request, Connection $c): bool
    {
        return true; // The secret address was checked already. IndiaMART does not sign its calls.
    }

    public function events(Request $request, Connection $c): array
    {
        $data = LeadCapture::scrub($request->all());
        $lead = $data['RESPONSE'] ?? $data;
        $leads = array_filter(is_array($lead) ? (array_is_list($lead) ? $lead : [$lead]) : [], is_array(...));

        return array_values(array_map(fn ($l) => [$l['UNIQUE_QUERY_ID'] ?? null, $l], array_filter($leads)));
    }

    public function reply(): Response
    {
        return response('{"code":200,"status":"success"}', 200, ['Content-Type' => 'application/json']);
    }

    protected function read(array $p, Connection $c): array
    {
        $v = fn (string $key) => is_scalar($p[$key] ?? null) ? trim((string) $p[$key]) : '';
        $type = $v('QUERY_TYPE');

        return ['name' => $v('SENDER_NAME'), 'phone' => $v('SENDER_MOBILE') ?: $v('SENDER_PHONE') ?: $v('SENDER_MOBILE_ALT'), 'alt_phone' => $v('SENDER_MOBILE_ALT') ?: $v('SENDER_PHONE_ALT'), 'email' => $v('SENDER_EMAIL') ?: $v('SENDER_EMAIL_ALT'),
            'company_name' => $v('SENDER_COMPANY'), 'pickup_address' => $v('SENDER_ADDRESS'), 'pickup_city' => $v('SENDER_CITY'), 'pickup_state' => $v('SENDER_STATE'), 'pickup_pincode' => $v('SENDER_PINCODE'),
            'requirements' => trim($v('SUBJECT')."\n".trim(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $v('QUERY_MESSAGE'))))), 'form' => self::TYPES[$type] ?? ($type ?: null),
            'answers' => ['Product' => $v('QUERY_PRODUCT_NAME'), 'Category' => $v('QUERY_MCAT_NAME'), 'Enquiry time' => $v('QUERY_TIME'), 'Call length in seconds' => $v('CALL_DURATION') === '0' ? '' : $v('CALL_DURATION')]];
    }

    /** Ask for everything since the last time. Limits: once in 5 minutes, and at most 7 days at once. */
    public function pull(Connection $c): int
    {
        $memory = "indiamart-pulled:{$c->id}";
        $since = Cache::get($memory);
        // A little overlap; the lead number stops doubles.
        $from = max($since ? $since - 1800 : now()->subDay()->timestamp, now()->subDays(7)->addHour()->timestamp);
        $now = now();
        $zone = 'Asia/Kolkata';
        try {
            $answer = Http::timeout(30)->acceptJson()->get(self::URL, ['glusr_crm_key' => $c->get('pull_key'), 'start_time' => now()->setTimestamp($from)->setTimezone($zone)->format('d-M-YH:i:s'), 'end_time' => $now->copy()->setTimezone($zone)->format('d-M-YH:i:s')]);
        } catch (ConnectionException) {
            // The original message holds the address with the key in it.
            throw new \RuntimeException('IndiaMART did not answer. Packo tries again in 10 minutes.');
        }
        $code = (int) ($answer->json('CODE') ?? $answer->status());
        if ($code === 429) {
            return 0; // Asked too soon. The next round gets everything since the last time that worked.
        }
        if ($code === 401) {
            throw new \RuntimeException('IndiaMART does not accept the Pull API key. It may have expired. Make a new one and save it here.');
        }
        if (! in_array($code, [200, 204], true)) {
            throw new \RuntimeException('IndiaMART could not give the leads: '.mb_substr((string) ($answer->json('MESSAGE') ?? "code {$code}"), 0, 200));
        }
        $new = 0;
        foreach (array_filter((array) $answer->json('RESPONSE'), is_array(...)) as $lead) {
            try {
                $event = HookEvent::create(['connection_id' => $c->id, 'event_id' => isset($lead['UNIQUE_QUERY_ID']) ? mb_substr((string) $lead['UNIQUE_QUERY_ID'], 0, 190) : sha1(json_encode($lead)), 'payload' => LeadCapture::scrub($lead)]);
                HandleHookEvent::dispatch($event->id);
                $new++;
            } catch (UniqueConstraintViolationException) {
                // It came through the Push API, or in an earlier round.
            }
        }
        Cache::forever($memory, $now->timestamp);
        if ($new) {
            $c->update(['last_event_at' => now()]);
        }

        return $new;
    }
}
