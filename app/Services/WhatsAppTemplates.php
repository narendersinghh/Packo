<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\WaTemplate;

class WhatsAppTemplates
{
    /** Copy the templates from Meta. Names and variables chosen in Packo stay. Returns how many Meta has. */
    public static function sync(Connection $c): int
    {
        $now = now();
        $seen = [];
        $query = ['fields' => 'id,name,language,status,category,components,parameter_format,rejected_reason', 'limit' => 100];
        for ($page = 0; $page < 30; $page++) {
            $r = WhatsAppApi::get($c, $c->get('business_id').'/message_templates', $query);
            foreach ($r['data'] ?? [] as $row) {
                $t = WaTemplate::firstOrNew(['name' => $row['name'], 'language' => $row['language']]);
                $t->fill(['meta_id' => (string) $row['id'], 'status' => $row['status'], 'category' => $row['category'], 'components' => $row['components'] ?? [], 'format' => $row['parameter_format'] ?? 'POSITIONAL',
                    'reason' => in_array($row['rejected_reason'] ?? 'NONE', ['NONE', ''], true) ? null : ucfirst(strtolower(str_replace('_', ' ', $row['rejected_reason']))), 'synced_at' => $now]);
                if (! $t->exists) {
                    $alias = mb_substr($row['name'], 0, 60);
                    $t->alias = WaTemplate::where('alias', $alias)->exists() ? mb_substr($row['name'], 0, 44).' '.$row['language'] : $alias;
                    $t->alias = WaTemplate::where('alias', $t->alias)->exists() ? null : $t->alias;
                    $t->map = self::guess($t);
                }
                $t->save();
                $seen[] = $t->id;
            }
            $after = $r['paging']['cursors']['after'] ?? null;
            if (! $after || ! isset($r['paging']['next'])) {
                WaTemplate::whereNotIn('id', $seen)->where('status', '!=', 'REMOVED')->get()->each->update(['status' => 'REMOVED']);
                break;
            }
            $query['after'] = $after;
        }

        return count($seen);
    }

    /** Named variables such as {{first_name}} often say what they need. A number says nothing, but the words before it may: "Hello {{1}}", "from {{2}} to {{3}}". */
    private static function guess(WaTemplate $t): array
    {
        $same = ['customer_name' => 'name', 'customer' => 'name', 'date' => 'move_date', 'moving_date' => 'move_date', 'from' => 'pickup_city', 'from_city' => 'pickup_city', 'to' => 'drop_city', 'to_city' => 'drop_city', 'company_name' => 'company', 'owner_name' => 'owner'];
        $body = (string) (collect($t->components)->first(fn ($c) => strtoupper($c['type'] ?? '') === 'BODY')['text'] ?? '');
        preg_match('/^\s*(?:hello|hi|hey|dear|namaste)\W+(\d+)\W/iu', $body, $hello);
        preg_match('/\bfrom \{\{(\d+)\}\} to \{\{(\d+)\}\}/i', $body, $way);
        $near = array_filter(['first_name' => $hello[1] ?? null, 'pickup_city' => $way[1] ?? null, 'drop_city' => $way[2] ?? null]);
        $map = [];
        foreach ($t->slots() as $s) {
            $field = $same[$s['name']] ?? ($s['part'] === 'body' ? array_search($s['name'], $near) : false) ?: $s['name'];
            if (isset(WaTemplate::FIELDS[$field])) {
                $map[$s['key']] = ['field' => $field, 'fallback' => null];
            }
        }

        return $map;
    }
}
