<?php

namespace App\Services;

use App\Models\Call;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Numbers about calls. A booking is credited to the last person who spoke to the customer in the 30 days before it.
 * Conversion takes the leads a person reached in the period and asks how many of them were booked, to that person's credit.
 */
class CallReport
{
    /** Change this to change the credit rule everywhere on the call report. */
    public const CREDIT_DAYS = 30;

    /** @param array{0: Carbon, 1: Carbon} $range */
    public function __construct(private array $range, private ?int $userId = null) {}

    private function calls(): Builder
    {
        return Call::whereBetween('started_at', $this->range)->when($this->userId, fn ($q, $id) => $q->where('user_id', $id));
    }

    /** Who gets the booking of lead l. */
    private static function credit(): string
    {
        return "(select c.user_id from calls c where c.lead_id = l.id and c.outcome = 'connected' and c.started_at <= l.booked_at
            and c.started_at >= date_sub(l.booked_at, interval ".self::CREDIT_DAYS.' day) order by c.started_at desc, c.id desc limit 1)';
    }

    public function people(): Collection
    {
        $company = app(Tenant::class)->id();
        [$from, $to] = $this->range;
        $rows = $this->calls()->toBase()->selectRaw("user_id, sum(direction = 'outgoing') as made, count(*) as calls, sum(outcome = 'connected') as connected, sum(".CallLog::MISSED.") as missed, sum(duration_sec) as talk,
            count(distinct case when outcome = 'connected' then lead_id end) as reached, sum(result = 'interested') as interested, sum(device_id is not null) as by_phone")->groupBy('user_id')->get()->keyBy('user_id');

        $booked = collect(DB::select('select x.user_id, count(*) as bookings, coalesce(sum(x.value_paise), 0) as value from (
                select l.value_paise, '.self::credit().' as user_id from leads l where l.company_id = ? and l.deleted_at is null and l.booked_at between ? and ?
            ) x where x.user_id is not null group by x.user_id', [$company, $from, $to]))->keyBy('user_id');

        $converted = collect(DB::select("select x.user_id, count(*) as total from (
                select l.id, ".self::credit()." as user_id from leads l where l.company_id = ? and l.deleted_at is null and l.booked_at >= ?
            ) x where x.user_id is not null and exists (
                select 1 from calls r where r.lead_id = x.id and r.user_id = x.user_id and r.outcome = 'connected' and r.started_at between ? and ?)
            group by x.user_id", [$company, $from, $from, $to]))->pluck('total', 'user_id');

        return $rows->keys()->merge($booked->keys())->unique()->when($this->userId, fn ($ids) => $ids->filter(fn ($id) => (int) $id === $this->userId))->map(function ($id) use ($rows, $booked, $converted) {
            $r = $rows[$id] ?? null;
            $reached = (int) ($r->reached ?? 0);
            $won = min($reached, (int) ($converted[$id] ?? 0));

            return ['user_id' => (int) $id, 'made' => (int) ($r->made ?? 0), 'calls' => (int) ($r->calls ?? 0), 'connected' => (int) ($r->connected ?? 0), 'missed' => (int) ($r->missed ?? 0), 'talk' => (int) ($r->talk ?? 0),
                'reached' => $reached, 'interested' => (int) ($r->interested ?? 0), 'by_phone' => (int) ($r->by_phone ?? 0), 'bookings' => (int) ($booked[$id]->bookings ?? 0), 'value' => (int) ($booked[$id]->value ?? 0),
                'converted' => $won, 'conversion' => $reached ? round($won / $reached * 100, 1) : null];
        })->sortBy([['bookings', 'desc'], ['connected', 'desc'], ['made', 'desc']])->values();
    }

    /** Outgoing calls by weekday (0 is Monday) and hour, with how many were answered. */
    public function hours(): array
    {
        return $this->calls()->where('direction', 'outgoing')->toBase()->selectRaw("weekday(started_at) as day, hour(started_at) as hour, count(*) as calls, sum(outcome = 'connected') as connected")->groupBy('day', 'hour')->get()
            ->map(fn ($r) => ['day' => (int) $r->day, 'hour' => (int) $r->hour, 'calls' => (int) $r->calls, 'connected' => (int) $r->connected])->all();
    }

    /** One bar for each day, or for each month when the period is long. Quiet days are shown as zero. */
    public function trend(): array
    {
        [$from, $to] = $this->range;
        $months = $from->diffInDays($to) > 62;
        $format = $months ? '%Y-%m-01' : '%Y-%m-%d';
        $rows = $this->calls()->toBase()->selectRaw("date_format(started_at, '{$format}') as day, count(*) as calls, sum(outcome = 'connected') as connected, sum(".CallLog::MISSED.') as missed')->groupBy('day')->get()->keyBy('day');
        $days = [];
        for ($d = $months ? $from->copy()->startOfMonth() : $from->copy(); $d <= $to; $months ? $d->addMonth() : $d->addDay()) {
            $r = $rows[$d->toDateString()] ?? null;
            $days[] = ['day' => $d->toDateString(), 'calls' => (int) ($r->calls ?? 0), 'connected' => (int) ($r->connected ?? 0), 'missed' => (int) ($r->missed ?? 0)];
        }

        return ['by' => $months ? 'month' : 'day', 'days' => $days];
    }

    public function outcomes(): Collection
    {
        return $this->calls()->toBase()->selectRaw('outcome, count(*) as total')->groupBy('outcome')->orderByDesc('total')->pluck('total', 'outcome')->map(fn ($n) => (int) $n);
    }
}
