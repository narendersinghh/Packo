<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Payment;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public static function period(?string $period): array
    {
        return match ($period) {
            'today' => [today(), now()], '7d' => [today()->subDays(6), now()], 'month' => [today()->startOfMonth(), now()],
            'last_month' => [today()->subMonthNoOverflow()->startOfMonth(), today()->subMonthNoOverflow()->endOfMonth()],
            'year' => [today()->subYear()->addDay(), now()], default => [today()->subDays(29), now()],
        };
    }

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $period = $request->validate(['period' => 'nullable|string|max:12'])['period'] ?? '30d';
        $range = self::period($period);
        $leads = fn () => Lead::visibleTo($user);
        $day = $leads()->whereBetween('created_at', $range)->toBase()->selectRaw('date(created_at) as day, count(*) as total')->groupBy('day')->pluck('total', 'day');
        $days = [];
        for ($d = $range[0]->copy(); $d <= $range[1] && count($days) < 370; $d->addDay()) {
            $days[] = ['day' => $d->toDateString(), 'value' => (int) ($day[$d->toDateString()] ?? 0)];
        }

        return Inertia::render('Dashboard', [
            'period' => $period,
            'stats' => [
                'leads' => $leads()->whereBetween('created_at', $range)->count(),
                'booked' => $leads()->whereBetween('booked_at', $range)->count(),
                'open_value' => (int) $leads()->whereNull('closed_at')->whereNull('booked_at')->sum('value_paise'),
                'collected' => (int) $this->visible(Payment::query())->whereNull('voided_at')->whereBetween('received_on', [$range[0]->toDateString(), $range[1]->toDateString()])
                    ->sum(DB::raw("case when kind = 'refund' then -1 * cast(amount_paise as signed) else cast(amount_paise as signed) end")),
                'due' => (int) $this->visible(Invoice::where(['type' => 'invoice', 'status' => 'issued']))->where('balance_paise', '>', 0)->sum('balance_paise'),
                'overdue_follow' => $leads()->whereNull('closed_at')->where('next_follow_up_at', '<', now())->count(),
            ],
            'days' => $days,
            'stages' => $leads()->toBase()->selectRaw('stage_id, count(*) as total')->groupBy('stage_id')->pluck('total', 'stage_id'),
            'sources' => $leads()->whereBetween('created_at', $range)->toBase()->selectRaw('source_id, count(*) as total, sum(booked_at is not null) as booked')->groupBy('source_id')->orderByDesc('total')->limit(8)->get()
                ->map(fn ($r) => ['source_id' => $r->source_id, 'total' => (int) $r->total, 'booked' => (int) $r->booked]),
            'followUps' => $leads()->whereNull('closed_at')->whereNotNull('next_follow_up_at')->where('next_follow_up_at', '<=', now()->endOfDay())->orderBy('next_follow_up_at')->limit(8)
                ->get(['id', 'name', 'phone', 'pickup_city', 'drop_city', 'next_follow_up_at', 'stage_id', 'do_not_call']),
            'moves' => $this->visible(Move::query())->whereNotIn('status', ['closed', 'cancelled', 'delivered'])->whereBetween('loading_date', [today()->subDays(3), today()->addDays(7)])
                ->with('lead:id,name,pickup_city,drop_city')->orderBy('loading_date')->limit(8)->get(['id', 'lead_id', 'number', 'status', 'loading_date', 'vehicle_number']),
            'team' => $user->seesAll() ? Task::where('status', 'pending')->toBase()->selectRaw('assignee_id, sum(due_at < ?) as late, count(*) as pending', [now()])->groupBy('assignee_id')->get()
                ->map(fn ($r) => ['user_id' => $r->assignee_id, 'late' => (int) $r->late, 'pending' => (int) $r->pending]) : [],
            'activity' => $this->visible(Activity::where('created_at', '>=', now()->subDays(30)))->has('lead')->with(['lead:id,name', 'user:id,name'])->latest('created_at')->latest('id')->limit(10)->get(),
        ]);
    }
}
