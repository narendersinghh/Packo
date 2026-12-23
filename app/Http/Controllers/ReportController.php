<?php

namespace App\Http\Controllers;

use App\Models\Call;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadStageChange;
use App\Models\Payment;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $f = $request->validate(['tab' => ['nullable', Rule::in(['leads', 'calls', 'money'])], 'period' => 'nullable|string|max:12']);
        $tab = $f['tab'] ?? 'leads';
        $range = DashboardController::period($f['period'] ?? null);

        return Inertia::render('Reports', ['tab' => $tab, 'period' => $f['period'] ?? '30d',
            'data' => match ($tab) {
                'calls' => $this->calls($range), 'money' => $this->money(), default => $this->leads($range)
            }]);
    }

    private function leads(array $range): array
    {
        $new = fn () => Lead::visibleTo(auth()->user())->whereBetween('created_at', $range)->toBase();
        $group = fn (string $column) => $new()->selectRaw("{$column} as id, count(*) as total, sum(booked_at is not null) as booked, sum(case when booked_at is not null then value_paise else 0 end) as value")
            ->groupBy($column)->orderByDesc('total')->get()->map(fn ($r) => ['id' => $r->id, 'total' => (int) $r->total, 'booked' => (int) $r->booked, 'value' => (int) $r->value]);

        return [
            'total' => $new()->count(), 'booked' => $new()->whereNotNull('booked_at')->count(),
            'lost' => Lead::visibleTo(auth()->user())->whereNotNull('lost_reason_id')->whereBetween('closed_at', $range)->count(),
            'days_to_book' => round((float) Lead::visibleTo(auth()->user())->whereBetween('booked_at', $range)->toBase()->selectRaw('avg(timestampdiff(hour, created_at, booked_at)) / 24 as d')->value('d'), 1),
            'sources' => $group('source_id'), 'owners' => $group('owner_id'),
            // How many of the period's leads ever reached each stage, from the recorded history.
            'funnel' => LeadStageChange::whereIn('lead_id', Lead::visibleTo(auth()->user())->whereBetween('created_at', $range)->select('id'))->toBase()
                ->selectRaw('to_stage_id as id, count(distinct lead_id) as total')->groupBy('to_stage_id')->pluck('total', 'id'),
            'reasons' => Lead::visibleTo(auth()->user())->whereNotNull('lost_reason_id')->whereBetween('closed_at', $range)->toBase()->selectRaw('lost_reason_id as id, count(*) as total')->groupBy('lost_reason_id')->orderByDesc('total')->get(),
        ];
    }

    /**
     * A booking is credited to the last person who spoke to the customer in the 30 days before it.
     * Conversion = leads reached in the period that were later booked and credited, divided by leads reached.
     */
    private function calls(array $range): array
    {
        $company = app(Tenant::class)->id();
        $me = auth()->user();
        $rows = Call::whereBetween('started_at', $range)->when(! $me->seesAll(), fn ($q) => $q->where('user_id', $me->id))->toBase()
            ->selectRaw("user_id, count(*) as calls, sum(outcome = 'connected') as connected, sum(direction = 'incoming') as incoming, sum(duration_sec) as talk,
                count(distinct case when outcome = 'connected' then lead_id end) as reached, sum(result = 'interested') as interested")->groupBy('user_id')->get();

        $booked = DB::select("
            select credited.user_id, count(*) as bookings, coalesce(sum(credited.value_paise), 0) as value from (
                select l.id, l.value_paise, (
                    select c.user_id from calls c where c.lead_id = l.id and c.outcome = 'connected'
                      and c.started_at <= l.booked_at and c.started_at >= date_sub(l.booked_at, interval 30 day)
                    order by c.started_at desc, c.id desc limit 1) as user_id
                from leads l where l.company_id = ? and l.deleted_at is null and l.booked_at is not null and l.booked_at >= ?
            ) credited
            where credited.user_id is not null and exists (
                select 1 from calls r where r.lead_id = credited.id and r.user_id = credited.user_id and r.outcome = 'connected' and r.started_at between ? and ?)
            group by credited.user_id", [$company, $range[0], $range[0], $range[1]]);
        $booked = collect($booked)->keyBy('user_id');

        return ['people' => $rows->map(fn ($r) => [
            'user_id' => $r->user_id, 'calls' => (int) $r->calls, 'connected' => (int) $r->connected, 'incoming' => (int) $r->incoming, 'talk' => (int) $r->talk, 'reached' => (int) $r->reached,
            'interested' => (int) $r->interested, 'bookings' => (int) ($booked[$r->user_id]->bookings ?? 0), 'value' => (int) ($booked[$r->user_id]->value ?? 0),
        ])->sortByDesc('bookings')->values(),
            'outcomes' => Call::whereBetween('started_at', $range)->when(! $me->seesAll(), fn ($q) => $q->where('user_id', $me->id))->toBase()->selectRaw('outcome, count(*) as total')->groupBy('outcome')->pluck('total', 'outcome')];
    }

    private function money(): array
    {
        $invoices = fn () => $this->visible(Invoice::where(['type' => 'invoice', 'status' => 'issued']));
        $age = $invoices()->where('balance_paise', '>', 0)->toBase()->selectRaw("case when due_date is null or due_date >= ? then 'not_due' when due_date >= ? then '1_7'
            when due_date >= ? then '8_30' else '30_plus' end as bucket, sum(balance_paise) as amount, count(*) as total", array_map(fn ($days) => today()->subDays($days)->toDateString(), [0, 7, 30]))->groupBy('bucket')->get();
        $from = today()->startOfMonth()->subMonths(5);
        $billed = $invoices()->where('issue_date', '>=', $from)->toBase()->selectRaw("date_format(issue_date, '%Y-%m') as m, sum(total_paise) as amount")->groupBy('m')->pluck('amount', 'm');
        $credited = $this->visible(Invoice::where(['type' => 'credit_note', 'status' => 'issued']))->where('issue_date', '>=', $from)->toBase()->selectRaw("date_format(issue_date, '%Y-%m') as m, sum(total_paise) as amount")->groupBy('m')->pluck('amount', 'm');
        $received = $this->visible(Payment::query())->whereNull('voided_at')->where('received_on', '>=', $from)->toBase()
            ->selectRaw("date_format(received_on, '%Y-%m') as m, sum(case when kind = 'refund' then -1 * cast(amount_paise as signed) else cast(amount_paise as signed) end) as amount")->groupBy('m')->pluck('amount', 'm');

        return ['ageing' => $age->mapWithKeys(fn ($r) => [$r->bucket => ['amount' => (int) $r->amount, 'total' => (int) $r->total]]),
            'months' => array_map(function ($i) use ($from, $billed, $credited, $received) {
                $m = $from->copy()->addMonths($i)->format('Y-m');

                return ['month' => $m, 'billed' => (int) ($billed[$m] ?? 0) - (int) ($credited[$m] ?? 0), 'received' => (int) ($received[$m] ?? 0)];
            }, range(0, 5))];
    }
}
