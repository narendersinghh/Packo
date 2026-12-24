<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Tenant;

/** A message layout that Meta approved. Its variables are called slots here: body_1, header_1, button_0 and so on. */
class WaTemplate extends Record
{
    use Audited;

    /** What can fill a slot. The last ones have no place on the lead: whoever sends the message gives them. */
    public const FIELDS = [
        'first_name' => 'Customer first name', 'name' => 'Customer full name', 'lead_number' => 'Lead number', 'pickup_city' => 'Pickup city', 'drop_city' => 'Drop city',
        'move_date' => 'Move date', 'home_size' => 'Home size', 'owner' => 'Lead owner name', 'company' => 'Our company name',
        'link' => 'Given when sending: link', 'amount' => 'Given when sending: amount', 'number' => 'Given when sending: document number', 'date' => 'Given when sending: date', 'text' => 'Given when sending: text',
    ];

    public const HEADERS = ['IMAGE' => 'image', 'VIDEO' => 'video', 'DOCUMENT' => 'document'];

    protected $casts = ['components' => 'array', 'map' => 'array', 'header_media_at' => 'datetime', 'synced_at' => 'datetime'];

    protected $hidden = ['header_path', 'header_media_id', 'header_media_at', 'components', 'meta_id', 'synced_at'];

    public function auditName(): ?string
    {
        return $this->alias ?? $this->name;
    }

    /** By its Packo name, or else by its name at Meta. */
    public static function named(string $name): ?self
    {
        return self::where('alias', $name)->first() ?? self::where('name', $name)->orderByRaw("status = 'APPROVED' desc")->orderBy('id')->first();
    }

    private function part(string $type): ?array
    {
        foreach ($this->components as $c) {
            if (strtoupper($c['type'] ?? '') === $type) {
                return $c;
            }
        }

        return null;
    }

    private static function names(?string $text): array
    {
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', (string) $text, $m);

        return array_values(array_unique($m[1]));
    }

    /** @return array<int, array{key: string, name: string, part: string, label: string, example: ?string}> */
    public function slots(): array
    {
        $slots = [];
        $add = function (string $part, string $key, string $name, ?string $example) use (&$slots) {
            $slots[] = ['key' => $key, 'name' => $name, 'part' => $part, 'label' => (ctype_digit($name) ? ['header' => 'Heading', 'body' => 'Message', 'button' => 'Button link'][$part]." {$name}" : ucfirst(str_replace('_', ' ', $name))), 'example' => $example];
        };
        $example = fn (array $c, string $part, string $name, int $i) => collect($c['example']["{$part}_text_named_params"] ?? [])->firstWhere('param_name', $name)['example']
            ?? ($part === 'header' ? ($c['example']['header_text'][$i] ?? null) : ($c['example']['body_text'][0][$i] ?? null));
        if (($h = $this->part('HEADER')) && ($h['format'] ?? '') === 'TEXT') {
            foreach (self::names($h['text'] ?? '') as $i => $n) {
                $add('header', "header_{$n}", $n, $example($h, 'header', $n, $i));
            }
        }
        if ($b = $this->part('BODY')) {
            foreach (self::names($b['text'] ?? '') as $i => $n) {
                $add('body', "body_{$n}", $n, $example($b, 'body', $n, $i));
            }
        }
        foreach ($this->part('BUTTONS')['buttons'] ?? [] as $i => $button) {
            foreach (self::names($button['url'] ?? '') as $n) {
                $add('button', "button_{$i}", $n, ((array) ($button['example'] ?? []))[0] ?? null);
            }
        }

        return $slots;
    }

    /** Why this template cannot be used, in plain words, or null when it can. */
    public function problem(): ?string
    {
        if ($this->status !== 'APPROVED') {
            return ['PENDING' => 'Meta has not approved this template yet.', 'IN_APPEAL' => 'Meta has not approved this template yet.', 'REJECTED' => 'Meta rejected this template.', 'PAUSED' => 'Meta paused this template because customers gave it poor feedback.',
                'DISABLED' => 'Meta switched off this template.', 'REMOVED' => 'This template no longer exists at Meta.'][$this->status] ?? 'Meta does not allow this template to be sent now.';
        }
        $format = strtoupper($this->part('HEADER')['format'] ?? 'TEXT');
        if (isset(self::HEADERS[$format]) && ! $this->header_path) {
            return 'Add the '.['IMAGE' => 'picture', 'VIDEO' => 'video', 'DOCUMENT' => 'document'][$format].' for the top of this template first, on the Templates page.';
        }
        $buttons = array_column($this->part('BUTTONS')['buttons'] ?? [], 'type');
        $known = ['HEADER', 'BODY', 'FOOTER', 'BUTTONS'];
        if ($this->category === 'AUTHENTICATION' || ! ($format === 'TEXT' || isset(self::HEADERS[$format])) || array_diff($buttons, ['URL', 'PHONE_NUMBER', 'QUICK_REPLY', 'VOICE_CALL', 'REQUEST_CONTACT_INFO'])
            || array_diff(array_map(fn ($c) => strtoupper($c['type'] ?? ''), $this->components), $known)) {
            return 'Packo cannot send this kind of template.';
        }

        return null;
    }

    public function headerFormat(): ?string
    {
        return self::HEADERS[strtoupper($this->part('HEADER')['format'] ?? '')] ?? null;
    }

    /** How to greet someone: "Mr Joseph Thomas" is Joseph. Empty when the name is only a phone number, as for a chat without a name. */
    public static function firstName(?string $name): string
    {
        $words = preg_split('/\s+/', trim(preg_replace('/^\s*((mr|mrs|ms|miss|dr|shri|sri|smt|kumari|prof|er|adv|capt|col|m\/s)\b[.\s]*)+/iu', '', (string) $name)));

        return preg_match('/\p{L}/u', $words[0]) ? $words[0] : '';
    }

    public static function field(string $field, ?Lead $lead): string
    {
        return trim((string) match ($field) {
            'first_name' => self::firstName($lead?->name), 'name' => preg_match('/\p{L}/u', (string) $lead?->name) ? $lead->name : '', 'lead_number' => $lead?->number,
            'pickup_city' => $lead?->pickup_city, 'drop_city' => $lead?->drop_city, 'move_date' => $lead?->move_date?->format('j M Y'), 'home_size' => $lead?->home_size,
            'owner' => $lead?->loadMissing('owner')->owner?->name, 'company' => app(Tenant::class)->company()->name, default => '',
        });
    }

    /**
     * Work out every slot. Values may be a plain list for the message body, or named by slot (body_1), variable (1 or first_name) or field (link).
     *
     * @return array{values: array<string, string>, missing: array<int, string>}
     */
    public function values(?Lead $lead, array $values = []): array
    {
        $list = array_is_list($values);
        $filled = $missing = [];
        $n = 0;
        foreach ($this->slots() as $slot) {
            $map = $this->map[$slot['key']] ?? [];
            $field = $map['field'] ?? '';
            $given = $list ? ($slot['part'] === 'body' ? ($values[$n++] ?? null) : null) : ($values[$slot['key']] ?? $values[$slot['name']] ?? $values[$field] ?? null);
            // Meta refuses line breaks and long gaps inside a variable.
            $value = trim(preg_replace('/\s+/u', ' ', (string) $given));
            $value = $value !== '' ? $value : (self::field($field, $lead) ?: trim((string) ($map['fallback'] ?? '')));
            if ($value === '') {
                $missing[] = isset(self::FIELDS[$field]) ? mb_strtolower(preg_replace('/^Given when sending: /', '', self::FIELDS[$field])) : $slot['label'];
            }
            $filled[$slot['key']] = mb_substr($value, 0, $slot['part'] === 'button' ? 1500 : 700);
        }

        return ['values' => $filled, 'missing' => $missing];
    }

    private static function put(string $text, string $part, array $values): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => $values["{$part}_{$m[1]}"] ?? $m[0], $text);
    }

    /** The text as the customer will see it. */
    public function text(array $values = []): string
    {
        $h = $this->part('HEADER');

        return implode("\n\n", array_filter([($h['format'] ?? '') === 'TEXT' ? self::put($h['text'] ?? '', 'header', $values) : '', self::put($this->part('BODY')['text'] ?? '', 'body', $values), $this->part('FOOTER')['text'] ?? '']));
    }

    public function buttonLabels(): array
    {
        return array_values(array_filter(array_column($this->part('BUTTONS')['buttons'] ?? [], 'text')));
    }

    /** The "template" part of Meta's send request. */
    public function payload(array $values, ?string $mediaId = null): array
    {
        $parameter = fn (array $s) => ['type' => 'text', ...(ctype_digit($s['name']) ? [] : ['parameter_name' => $s['name']]), 'text' => $values[$s['key']] ?? ''];
        $slots = collect($this->slots())->groupBy('part');
        $components = [];
        if ($media = $this->headerFormat()) {
            $components[] = ['type' => 'header', 'parameters' => [['type' => $media, $media => ['id' => $mediaId, ...($media === 'document' ? ['filename' => $this->header_name] : [])]]]];
        } elseif ($slots->has('header')) {
            $components[] = ['type' => 'header', 'parameters' => $slots['header']->map($parameter)->values()->all()];
        }
        if ($slots->has('body')) {
            $components[] = ['type' => 'body', 'parameters' => $slots['body']->map($parameter)->values()->all()];
        }
        foreach ($slots['button'] ?? [] as $s) {
            $index = substr($s['key'], 7);
            // A whole link is cut down to the part that follows the fixed address in the template.
            $fixed = strstr($this->part('BUTTONS')['buttons'][(int) $index]['url'] ?? '', '{{', true) ?: '';
            $value = $values[$s['key']] ?? '';
            $value = $fixed !== '' && str_starts_with($value, $fixed) ? substr($value, strlen($fixed)) : $value;
            $value = preg_replace_callback('~[^A-Za-z0-9\-._\~/?=&%#+]+~', fn ($m) => rawurlencode($m[0]), $value);
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => $index, 'parameters' => [[...$parameter($s), 'text' => $value]]];
        }

        return ['name' => $this->name, 'language' => ['code' => $this->language], ...($components ? ['components' => $components] : [])];
    }

    /** What the screens show. */
    public function toScreen(): array
    {
        // In the text each variable carries its slot name, because {{1}} may stand in the heading and in the message.
        $marks = array_map(fn ($s) => '{{'.$s['key'].'}}', array_column($this->slots(), null, 'key'));
        // What will stand there, once someone chose it: "Customer first name" says more than "Message 1".
        $says = fn (array $s) => ($f = self::FIELDS[$this->map[$s['key']]['field'] ?? ''] ?? null) ? ucfirst(preg_replace('/^Given when sending: /', '', $f)) : $s['label'];

        return [...$this->only('id', 'name', 'alias', 'language', 'category', 'status', 'reason', 'header_name'), 'text' => $this->text($marks), 'buttons' => $this->buttonLabels(), 'slots' => array_map(fn ($s) => [...$s, 'says' => $says($s)], $this->slots()),
            'map' => (object) ($this->map ?? []), 'problem' => $this->problem(), 'header' => $this->headerFormat()];
    }
}
