<?php

namespace App\Services;

use App\Models\CapturedLead;
use App\Models\CustomField;
use App\Models\Lead;
use App\Models\Source;
use App\Models\Task;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns an enquiry from any outside source into a lead. A known phone number never makes a second lead: the enquiry goes to
 * the timeline of the lead that is there, and a lost lead opens again. What cannot become a lead is kept and shown on Captured leads.
 */
class LeadCapture
{
    /** Lead details a source may send, with the words used for them on screen. */
    public const FIELDS = ['name' => 'Name', 'phone' => 'Phone', 'alt_phone' => 'Second phone', 'email' => 'Email', 'company_name' => 'Company', 'move_type' => 'Moving', 'home_size' => 'Home size', 'move_date' => 'Moving date',
        'pickup_address' => 'Pickup address', 'pickup_city' => 'Pickup city', 'pickup_state' => 'Pickup state', 'pickup_pincode' => 'Pickup PIN code', 'pickup_floor' => 'Pickup floor',
        'drop_address' => 'Drop address', 'drop_city' => 'Drop city', 'drop_state' => 'Drop state', 'drop_pincode' => 'Drop PIN code', 'drop_floor' => 'Drop floor', 'requirements' => 'Message'];

    private const LENGTHS = ['name' => 120, 'company_name' => 120, 'home_size' => 30, 'pickup_address' => 300, 'pickup_city' => 80, 'drop_address' => 300, 'drop_city' => 80];

    private const FINISHED = ['added', 'joined', 'reopened', 'test', 'spam'];

    /**
     * @param  array  $enquiry  lead details named as in FIELDS, and optionally: custom [field id => value], answers [question => answer],
     *                          external_id, source or source_id, campaign, campaign_id, ad, ad_id, form, form_id, landing_page, test, spam
     */
    public static function take(string $via, array $enquiry, ?int $eventId = null): CapturedLead
    {
        $enquiry = self::scrub($enquiry);
        $row = self::row($via, $enquiry['external_id'] ?? null, $eventId);
        if (in_array($row->result, self::FINISHED, true)) {
            return $row;
        }
        $text = fn (string $key, int $max) => ($v = trim((string) ($enquiry[$key] ?? ''))) === '' ? null : mb_substr($v, 0, $max);
        $names = [];
        foreach (['campaign', 'ad', 'form'] as $c) {
            $names[$c.'_id'] = $text($c.'_id', 60);
            // Some services send only a number. A name given to it earlier is used again.
            $names[$c] = $text($c, 190) ?? ($names[$c.'_id'] ? CapturedLead::where(['via' => $via, $c.'_id' => $names[$c.'_id']])->whereNotNull($c)->latest('id')->value($c) : null);
        }
        $row->update([...$names, 'data' => $enquiry, 'name' => $text('name', 190), 'phone' => $text('phone', 60), 'landing_page' => $text('landing_page', 500), 'source_id' => self::source($via, $enquiry)]);

        return match (true) {
            ! empty($enquiry['test']) => self::finish($row, 'test'),
            ! empty($enquiry['spam']) => self::finish($row, 'spam', (string) $enquiry['spam']),
            default => self::process($row),
        };
    }

    /** Something arrived, but its details could not be fetched. It stays visible until a later try works. */
    public static function failed(string $via, ?string $externalId, ?int $eventId, string $message, array $enquiry = []): void
    {
        $row = self::row($via, $externalId, $eventId);
        if (! in_array($row->result, self::FINISHED, true)) {
            $row->update(['data' => self::scrub($enquiry) ?: $row->data]);
            self::finish($row, 'failed', $message);
        }
    }

    /** Try again, with corrections typed by a person. Also turns "spam" into a lead when it was a real customer. */
    public static function again(CapturedLead $row, array $corrections = []): CapturedLead
    {
        $row->update(['data' => [...$row->data, ...array_filter($corrections, filled(...))], ...array_filter(array_intersect_key($corrections, ['name' => 1, 'phone' => 1]), filled(...))]);

        return self::process($row);
    }

    private static function row(string $via, ?string $externalId, ?int $eventId): CapturedLead
    {
        $externalId = filled($externalId) ? mb_substr($externalId, 0, 190) : null;
        $find = fn () => $externalId || $eventId ? CapturedLead::where('via', $via)->where(fn ($q) => $q->when($externalId, fn ($q) => $q->orWhere('external_id', $externalId))->when($eventId, fn ($q) => $q->orWhere('hook_event_id', $eventId)))->first() : null;
        try {
            return $find() ?? CapturedLead::create(['via' => $via, 'external_id' => $externalId, 'hook_event_id' => $eventId, 'result' => 'waiting', 'data' => []]);
        } catch (UniqueConstraintViolationException) {
            return $find();
        }
    }

    private static function finish(CapturedLead $row, string $result, ?string $error = null, ?Lead $lead = null): CapturedLead
    {
        $row->update(['result' => $result, 'error' => $error === null ? null : mb_substr($error, 0, 500), 'lead_id' => $lead?->id, 'origin_lead_id' => $result === 'added' ? $lead?->id : null]);

        return $row;
    }

    private static function process(CapturedLead $row): CapturedLead
    {
        [$fields, $extra] = self::fit($row->data);
        if (empty($fields['phone'])) {
            return self::finish($row, 'invalid', isset($row->data['phone']) && trim((string) $row->data['phone']) !== '' ? 'The phone number is not complete or not right.' : 'There is no phone number.');
        }
        $key = Lead::phoneKey($fields['phone']);
        try {
            // Two enquiries from one customer can arrive in the same second, for example from a form and from IndiaMART.
            return Cache::lock('capture:'.app(Tenant::class)->id().':'.$key, 30)->block(15, fn () => DB::transaction(function () use ($row, $fields, $extra, $key) {
                $row = CapturedLead::lockForUpdate()->findOrFail($row->id);
                if ($row->lead_id) {
                    return $row;
                }
                $lead = Lead::where('phone_key', $key)->orderByRaw('closed_at is null desc')->latest('id')->lockForUpdate()->first();

                return $lead ? self::join($row, $lead, $fields, $extra) : self::add($row, $fields, $extra);
            }));
        } catch (Throwable $e) {
            self::finish($row, 'failed', 'Something went wrong while saving. Try again.');
            throw $e;
        }
    }

    private static function add(CapturedLead $row, array $fields, array $extra): CapturedLead
    {
        $text = self::text($row, [], $extra);
        $fields['requirements'] = mb_substr(implode("\n", array_filter([$fields['requirements'] ?? null, self::lines($extra)])), 0, 5000) ?: null;
        $lead = Leads::create(['name' => 'Name not given', ...$fields, 'source_id' => $row->source_id]);
        $lead->log('enquiry', $text);

        return self::finish($row, 'added', null, $lead);
    }

    private static function join(CapturedLead $row, Lead $lead, array $fields, array $extra): CapturedLead
    {
        $lost = $lead->stage->kind === 'lost';
        $lead->log('enquiry', 'Enquired again. '.self::text($row, $fields, $extra));
        // New answers fill the gaps. For a lost lead they replace the old move, because this is a new plan.
        // Anyone can type a phone number, so an email from here never becomes the address that quotations and invoices go to.
        $fresh = array_filter(array_diff_key($fields, ['name' => 1, 'phone' => 1, 'email' => 1, 'requirements' => 1, 'custom' => 1]), fn ($v, $k) => $lost || blank($lead->{$k}), ARRAY_FILTER_USE_BOTH);
        if (isset($fields['custom'])) {
            $fresh['custom'] = $lost ? $fields['custom'] + ($lead->custom ?? []) : array_filter($lead->custom ?? [], filled(...)) + $fields['custom'];
        }
        if (! $lead->source_id && $row->source_id) {
            $fresh['source_id'] = $row->source_id;
        }
        if ($fresh) {
            $lead->update($fresh);
        }
        if ($lost) {
            Leads::moveTo($lead, Leads::stage('initial'));
        }
        if (($lost || ! $lead->owner_id) && ! $lead->owner?->active && app(Tenant::class)->company()->setting('auto_assign') && $next = Leads::nextOwner()) {
            Leads::assign($lead, $next->id);
        }
        $title = 'Enquired again: call the customer';
        if ($lead->owner_id && ! Task::where(['lead_id' => $lead->id, 'title' => $title, 'status' => 'pending'])->exists()) {
            Task::create(['lead_id' => $lead->id, 'assignee_id' => $lead->owner_id, 'title' => $title, 'type' => 'Call', 'priority' => 'high', 'due_at' => now()->addHour()]);
        }

        return self::finish($row, $lost ? 'reopened' : 'joined', null, $lead);
    }

    /** Everything that arrived, in words, for the Captured leads page. */
    public static function details(CapturedLead $row): array
    {
        $known = array_combine(array_values(self::FIELDS), array_map(fn ($key) => is_scalar($row->data[$key] ?? null) ? (string) $row->data[$key] : '', array_keys(self::FIELDS)));

        return array_filter($known + self::custom((array) ($row->data['custom'] ?? [])) + (array) ($row->data['answers'] ?? []), filled(...));
    }

    /** What the timeline says about this enquiry. */
    private static function text(CapturedLead $row, array $fields, array $extra): string
    {
        $known = ['Campaign' => $row->campaign ?? $row->campaign_id, 'Ad' => $row->ad ?? $row->ad_id, 'Form' => $row->form ?? $row->form_id, 'Page' => $row->landing_page];
        foreach (array_diff_key($fields, ['phone' => 1, 'custom' => 1]) as $key => $value) {
            $known[self::FIELDS[$key]] = str_ends_with($key, '_state') ? India::STATES[$value] : $value;
        }

        return mb_substr(trim('From '.(CapturedLead::VIA[$row->via] ?? $row->via)."\n".self::lines($known + self::custom($fields['custom'] ?? []) + $extra)), 0, 10000);
    }

    /** Answers to the company's own fields, with their names. */
    private static function custom(array $values): array
    {
        $out = [];
        foreach ($values ? CustomField::whereIn('id', array_keys($values))->get(['id', 'label', 'type']) : [] as $f) {
            $value = $values[$f->id];
            $out[$f->label] = $f->type === 'yesno' && filled($value) ? ($value ? 'Yes' : 'No') : $value;
        }

        return $out;
    }

    private static function lines(array $pairs): string
    {
        return implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($pairs = array_filter($pairs, filled(...))), $pairs));
    }

    /** The company's source with this name. Made when it is missing, so reports always know where a lead came from. */
    private static function source(string $via, array $enquiry): ?int
    {
        if (! empty($enquiry['source_id']) && $id = Source::whereKey($enquiry['source_id'])->value('id')) {
            return $id;
        }
        $name = mb_substr(trim((string) ($enquiry['source'] ?? '')), 0, 60) ?: (CapturedLead::VIA[$via] ?? $via);
        try {
            return (Source::where('name', $name)->first() ?? Source::create(['name' => $name]))->id;
        } catch (UniqueConstraintViolationException) {
            return Source::where('name', $name)->value('id');
        }
    }

    /**
     * Sort what arrived into lead fields and the rest. A value that does not fit its field is kept as text instead of being lost.
     *
     * @return array{0: array, 1: array}
     */
    private static function fit(array $data): array
    {
        $fields = [];
        $extra = array_filter((array) ($data['answers'] ?? []), filled(...));
        foreach (self::FIELDS as $key => $label) {
            $value = trim((string) (is_scalar($data[$key] ?? null) ? $data[$key] : ''));
            if ($value === '') {
                continue;
            }
            $good = match (true) {
                $key === 'requirements' => mb_substr($value, 0, 5000),
                in_array($key, ['phone', 'alt_phone'], true) => self::phone($value),
                $key === 'email' => mb_strlen($value) <= 255 && filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null,
                $key === 'move_date' => self::date($value),
                $key === 'move_type' => self::moveType($value),
                str_ends_with($key, '_state') => self::state($value),
                str_ends_with($key, '_pincode') => preg_match('/^\d{6}$/', $pin = str_replace(' ', '', $value)) ? $pin : null,
                str_ends_with($key, '_floor') => preg_match('/^-?\d{1,3}$/', $value) && $value >= -5 && $value <= 120 ? (int) $value : (preg_match('/^ground/i', $value) ? 0 : null),
                default => mb_strlen($value) <= self::LENGTHS[$key] ? $value : null,
            };
            $good === null ? $extra[$label] = $value : $fields[$key] = $good;
        }
        if (! isset($fields['name']) && isset($extra['Name'])) {
            $fields['name'] = mb_substr($extra['Name'], 0, 120);
        }
        if ($custom = array_filter((array) ($data['custom'] ?? []), filled(...))) {
            $fields['custom'] = $custom;
        }

        return [$fields, $extra];
    }

    /** Indian numbers become ten digits, others keep their country code. Null when it cannot be a phone number. */
    public static function phone(string $value): ?string
    {
        // Two numbers in one box: use the first one.
        $value = trim(preg_split('#[/,;|]#', $value, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');
        $value = preg_replace('/^\s*p:/i', '', $value);
        $digits = preg_replace('/\D/', '', $value);
        if (preg_match('/^(?:0|91|0091)?([6-9]\d{9})$/', $digits, $m)) {
            return $m[1];
        }
        $digits = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
        if (preg_match('/[a-z]{3}/i', $value) || strlen($digits) < 10 || strlen($digits) > 15 || preg_match('/^(\d)\1+$/', $digits)) {
            return null;
        }

        return (str_starts_with(trim($value), '+') || str_starts_with(trim($value), '00') ? '+' : '').$digits;
    }

    /** Dates in India are written day first. Words such as "next week" are not a date. */
    public static function date(string $value): ?string
    {
        if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4}|\d{2})\b#', $value, $m)) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];

            return checkdate((int) $m[2], (int) $m[1], $year) ? sprintf('%04d-%02d-%02d', $year, $m[2], $m[1]) : null;
        }
        $p = date_parse($value);
        if ($p['error_count'] || $p['warning_count'] || ! $p['year'] || ! $p['month'] || ! $p['day'] || isset($p['relative']) || $p['year'] < 2000 || $p['year'] > 2100) {
            return null;
        }

        // A spreadsheet sends midnight in India as the evening before in world time.
        return Carbon::parse($value)->setTimezone(config('app.timezone'))->toDateString();
    }

    private static function moveType(string $value): ?string
    {
        return match (true) {
            (bool) preg_match('/office|commercial|corporate|shop/i', $value) => 'office', (bool) preg_match('/\b(car|bike|vehicle|scooter)/i', $value) => 'vehicle',
            (bool) preg_match('/storage|warehouse|godown/i', $value) => 'storage', (bool) preg_match('/home|house|flat|domestic|residen|local|intercity/i', $value) => 'home',
            strtolower($value) === 'other' => 'other', default => null,
        };
    }

    private static function state(string $value): ?string
    {
        return isset(India::STATES[$value]) ? $value : (array_search(strtolower($value), array_map(strtolower(...), India::STATES), true) ?: null);
    }

    /**
     * Sort questions with free wording, such as sheet headings, into lead details. Headings the admin has matched come first.
     *
     * @param  array  $pairs  [heading => value]
     * @param  array  $matched  [lead detail => heading]
     */
    public static function map(array $pairs, array $matched = []): array
    {
        $plain = fn (string $s) => trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($s)));
        $by = [];
        foreach ($matched as $field => $heading) {
            if (filled($heading)) {
                $by[$plain($heading)] = $field;
            }
        }
        $out = ['answers' => []];
        $parts = [];
        foreach ($pairs as $heading => $value) {
            $value = is_array($value) ? implode(', ', array_filter($value, is_scalar(...))) : (is_bool($value) ? ($value ? 'Yes' : 'No') : trim((string) $value));
            if ($value === '') {
                continue;
            }
            $field = $by[$plain((string) $heading)] ?? null;
            $guess = $field ?? self::guess($plain((string) $heading));
            if (in_array($guess, ['first_name', 'last_name'], true)) {
                $parts[$guess] = $value;
            } elseif ($guess && ! isset($out[$guess]) && ($field || ! isset($matched[$guess]) || blank($matched[$guess]))) {
                $out[$guess] = $value;
            } else {
                $out['answers'][Str::limit(Str::ucfirst(trim(str_replace('_', ' ', (string) $heading))), 120, '')] = $value;
            }
        }
        if ($parts && ! isset($out['name'])) {
            $out['name'] = trim(($parts['first_name'] ?? '').' '.($parts['last_name'] ?? ''));
        }

        return $out;
    }

    private static function guess(string $h): ?string
    {
        $end = preg_match('/\b(from|pickup|pick up|origin|current|source city|loading)\b/', $h) ? 'pickup' : (preg_match('/\b(to|drop|destination|delivery|new|unloading)\b/', $h) ? 'drop' : null);

        return match (true) {
            (bool) preg_match('/^first name$/', $h) => 'first_name', (bool) preg_match('/^(last name|surname)$/', $h) => 'last_name',
            (bool) preg_match('/^(alt|alternate|alternative|second|other) (phone|mobile|contact)/', $h) => 'alt_phone',
            (bool) preg_match('/^((your|user|customer|work|verified) )?(phone|mobile|contact|whatsapp|cell)( (number|no|phone))?( verified)?$/', $h) => 'phone',
            (bool) preg_match('/^((your|user|work) )?e ?mail( (address|id))?$/', $h) => 'email',
            (bool) preg_match('/^((your|full|customer|client|contact|lead) )*name$/', $h) => 'name',
            (bool) preg_match('/^(company|business|organi[sz]ation)( name)?$/', $h) => 'company_name',
            (bool) preg_match('/\b(bhk|(home|house|flat) (size|type)|size of (home|house|flat))\b/', $h) => 'home_size',
            (bool) preg_match('/\b(moving|shifting|move|shift|pickup|loading) (date|day)\b|\bdate of (moving|shifting)\b|when .*(mov|shift)/', $h) => 'move_date',
            (bool) preg_match('/^((type of|service) )?(moving|shifting|move|service)( type)?$/', $h) => 'move_type',
            (bool) preg_match('/^((your|customer|any) )?(message|requirements?|details|comments?|remarks|query|notes?)$/', $h) => 'requirements',
            (bool) preg_match('/\b(pin ?code|pin|postal code|zip|post code)\b/', $h) => ($end ?? 'pickup').'_pincode',
            (bool) preg_match('/\bfloor\b/', $h) => ($end ?? 'pickup').'_floor',
            (bool) preg_match('/\baddress\b/', $h) => ($end ?? 'pickup').'_address',
            (bool) preg_match('/^(state|region|province)$/', $h) => 'pickup_state',
            $h === 'city' => 'pickup_city',
            $end && preg_match('/^((moving|shifting|move|shift|city|location|place|which city|current|new|pickup|pick up|drop|origin|destination|delivery|are you|you|your|from|to|do|want|where|which|will|be|is|the|in|what) ?)+$/', $h) => $end.'_city',
            default => null,
        };
    }

    /** Broken characters would stop the row from being saved. */
    public static function scrub(array $data): array
    {
        array_walk_recursive($data, function (&$v) {
            $v = is_string($v) ? mb_substr(mb_scrub(str_replace("\0", '', $v)), 0, 10000) : $v;
        });

        return $data;
    }
}
