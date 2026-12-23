<?php

namespace App\Http\Controllers;

use App\Models\WaMessage;
use App\Services\WhatsAppCampaigns;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** WhatsApp messages, answers and reply times. Sales staff see their own figures. */
class WaReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $period = $request->validate(['period' => 'nullable|string|max:12'])['period'] ?? '30d';
        $range = DashboardController::period($period);
        $me = auth()->user();
        $all = $me->seesAll();
        $sent = WaMessage::where(['direction' => 'out', 'sender' => 'person'])->whereBetween('created_at', $range)->when(! $all, fn ($q) => $q->where('user_id', $me->id))->toBase()
            ->selectRaw("user_id, count(*) as messages, count(distinct chat_id) as chats, sum(status = 'failed') as failed")->groupBy('user_id')->get()->keyBy('user_id');

        // One question is everything a customer wrote until someone answered. The answer counts for the person who wrote it.
        // Answers of the bot or AI close a question too, but count for nobody.
        $replies = DB::select("
            select answered_by as user_id, count(*) as replies, avg(wait) as wait, sum(wait <= 900) as fast from (
                select min(case when direction = 'in' then created_at end) as asked, timestampdiff(second, min(case when direction = 'in' then created_at end), max(case when direction = 'out' then created_at end)) as wait,
                    max(case when direction = 'out' and sender = 'person' then user_id end) as answered_by
                from (
                    select chat_id, direction, sender, user_id, created_at, coalesce(sum(direction = 'out') over (partition by chat_id order by id rows between unbounded preceding and 1 preceding), 0) as part
                    from wa_messages where company_id = ? and created_at between ? and ? and (direction = 'in' or (sender in ('person', 'bot', 'ai') and status <> 'failed'))
                ) m group by chat_id, part
            ) q where asked is not null and wait is not null and answered_by is not null ".($all ? '' : 'and answered_by = ? ').'group by answered_by', [app(Tenant::class)->id(), ...$range, ...($all ? [] : [$me->id])]);
        $replies = collect($replies)->keyBy('user_id');

        $people = $sent->keys()->merge($replies->keys())->unique()->map(fn ($id) => ['user_id' => $id ?: null, 'messages' => (int) ($sent[$id]->messages ?? 0), 'chats' => (int) ($sent[$id]->chats ?? 0), 'failed' => (int) ($sent[$id]->failed ?? 0),
            'replies' => (int) ($replies[$id]->replies ?? 0), 'wait' => isset($replies[$id]) ? (int) round($replies[$id]->wait) : null, 'fast' => (int) ($replies[$id]->fast ?? 0)])->sortByDesc('messages')->values();

        return Inertia::render('Inbox/Report', ['period' => $period, 'people' => $people, 'totals' => $all ? $this->totals($range) : null]);
    }

    private function totals(array $range): array
    {
        $rows = WaMessage::whereBetween('created_at', $range)->toBase()->selectRaw('direction, sender, status, billed, price_group, count(*) as n')->groupBy('direction', 'sender', 'status', 'billed', 'price_group')->get();
        $prices = WhatsAppCampaigns::prices();
        $cost = 0;
        foreach ($rows->where('billed', 1) as $r) {
            $price = WhatsAppCampaigns::price($r->price_group, $prices);
            $cost = $price === null || $cost === null ? null : $cost + $r->n * $price;
        }
        $out = $rows->where('direction', 'out');

        return ['received' => (int) $rows->where('direction', 'in')->sum('n'), 'chats' => WaMessage::where('direction', 'in')->whereBetween('created_at', $range)->distinct()->count('chat_id'), 'sent' => (int) $out->sum('n'),
            'delivered' => (int) $out->whereIn('status', ['delivered', 'read'])->sum('n'), 'read' => (int) $out->where('status', 'read')->sum('n'), 'failed' => (int) $out->where('status', 'failed')->sum('n'),
            'senders' => $out->groupBy('sender')->map(fn ($g) => (int) $g->sum('n')), 'cost' => $cost === null ? null : (int) round($cost / 1000)];
    }
}
