<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CallList;
use App\Models\CallListItem;
use App\Models\Company;
use App\Models\Lead;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CallLists
{
    public const MAX = 3000;

    /** Leads that match the filters, may be called, and are not waiting on another open list. */
    public static function leads(array $f): Builder
    {
        return CallQueue::callable(Lead::query())
            ->when($f['stages'] ?? null, fn ($q, $v) => $q->whereIn('leads.stage_id', $v), fn ($q) => $q->whereNull('leads.closed_at')->whereNull('leads.booked_at'))
            ->when($f['sources'] ?? null, fn ($q, $v) => $q->whereIn('leads.source_id', $v))
            ->when($f['owner'] ?? null, fn ($q, $v) => $v === 'none' ? $q->whereNull('leads.owner_id') : $q->where('leads.owner_id', (int) $v))
            ->when($f['city'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('leads.pickup_city', $v)->orWhere('leads.drop_city', $v)))
            ->when($f['tag'] ?? null, fn ($q, $v) => $q->whereJsonContains('leads.tags', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('leads.created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('leads.created_at', '<', date('Y-m-d', strtotime($v.' +1 day'))))
            ->when($f['move_from'] ?? null, fn ($q, $v) => $q->where('leads.move_date', '>=', $v))
            ->when($f['move_to'] ?? null, fn ($q, $v) => $q->where('leads.move_date', '<=', $v))
            ->when(isset($f['quiet_days']), fn ($q) => $q->whereNotExists(fn ($s) => $s->from('calls as r')->whereColumn('r.lead_id', 'leads.id')->whereRaw("(r.direction = 'outgoing' or r.outcome = 'connected')")
                ->when((int) $f['quiet_days'] > 0, fn ($s) => $s->where('r.started_at', '>', now()->subDays((int) $f['quiet_days'])))))
            ->whereNotExists(fn ($s) => $s->from('call_list_items as i')->join('call_lists as cl', 'cl.id', '=', 'i.call_list_id')->whereColumn('i.lead_id', 'leads.id')->where(['i.status' => 'pending', 'cl.status' => 'open']));
    }

    public static function create(array $data, array $filters, array $people, bool $keepOwner): CallList
    {
        return DB::transaction(function () use ($data, $filters, $people, $keepOwner) {
            // One list at a time for each company, so a lead cannot land on two lists.
            Company::whereKey(app(Tenant::class)->id())->lockForUpdate()->value('id');
            $leads = self::leads($filters)->orderByDesc('leads.created_at')->orderByDesc('leads.id')->limit(self::MAX)->get(['leads.id', 'leads.owner_id']);
            $list = CallList::create([...$data, 'filters' => (object) $filters, 'created_by' => auth()->id()]);
            $share = array_fill_keys($people, 0);
            $rows = [];
            // Leads that stay with their owner come first, so the rest can even out the numbers.
            $kept = $keepOwner ? array_intersect_key($leads->countBy('owner_id')->all(), $share) : [];
            $share = $kept + $share;
            foreach ($leads as $n => $lead) {
                $stays = $keepOwner && isset($share[$lead->owner_id]);
                $to = $stays ? $lead->owner_id : array_search(min($share), $share, true);
                $share[$to] += $stays ? 0 : 1;
                $rows[] = ['company_id' => $list->company_id, 'call_list_id' => $list->id, 'lead_id' => $lead->id, 'user_id' => $to, 'position' => $n + 1, 'created_at' => now(), 'updated_at' => now()];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                CallListItem::insert($chunk);
            }

            return $list;
        });
    }

    /** Share the calls that are left between these people. Calls planned at a time stay with who promised them, if they are still in. */
    public static function share(CallList $list, array $people): int
    {
        return DB::transaction(function () use ($list, $people) {
            $left = $list->items()->where('status', 'pending')->orderBy('position')->lockForUpdate()->get(['id', 'user_id', 'retry_at', 'result']);
            $share = array_fill_keys($people, []);
            [$promised, $open] = $left->partition(fn ($i) => $i->retry_at && $i->result === 'call_back' && isset($share[$i->user_id]));
            $promised->each(function ($i) use (&$share) { $share[$i->user_id][] = $i->id; });
            foreach ($open as $i) {
                $sizes = array_map('count', $share);
                $share[array_search(min($sizes), $sizes, true)][] = $i->id;
            }
            foreach ($share as $user => $ids) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    CallListItem::whereIn('id', $chunk)->update(['user_id' => $user]);
                }
            }
            AuditLog::record('shared a call list again', $list);

            return $left->count();
        });
    }
}
