<?php

namespace App\Services;

use App\Models\AcceptedWarning;
use App\Models\AuditLog;
use App\Models\JobVehicle;
use App\Models\JobWorker;
use App\Models\Move;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VendorCharge;
use App\Models\Worker;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Which vehicles and people go on which job, and the warnings about it. */
class Assignments
{
    /** Finished and cancelled jobs need no warnings. */
    private const DONE = ['delivered', 'closed', 'cancelled'];

    /** The days a job takes, or nulls when it has no dates yet. */
    public static function span(Move $move): array
    {
        $from = $move->packing_date ?? $move->loading_date ?? $move->delivery_date;
        $to = $move->delivery_date ?? $move->loading_date ?? $move->packing_date;

        return [$from?->toDateString(), $to?->toDateString()];
    }

    public static function days(string $from, string $to): int
    {
        return (int) round(Carbon::parse($from)->diffInDays(Carbon::parse($to))) + 1;
    }

    /** What is saved now, in the same shape as the form sends. */
    public static function current(Move $move): array
    {
        $crew = JobWorker::where('move_id', $move->id)->with('worker')->orderBy('id')->get();
        $charges = VendorCharge::where('move_id', $move->id)->whereNotNull('job_vehicle_id')->whereNull('voided_at')->get()->keyBy('job_vehicle_id');

        return [
            'vehicles' => JobVehicle::where('move_id', $move->id)->with('vehicle')->orderBy('id')->get()->map(function ($v) use ($crew, $charges) {
                $driver = $crew->firstWhere('job_vehicle_id', $v->id);

                return ['id' => $v->id, 'vehicle_id' => $v->vehicle_id, 'number' => $v->vehicle->number, 'type' => $v->vehicle->type, 'ownership' => $v->vehicle->ownership,
                    'from_date' => $v->from_date->toDateString(), 'to_date' => $v->to_date->toDateString(),
                    'driver_id' => $driver?->worker_id, 'driver_days' => $driver?->days, 'driver_name' => $driver->worker->name ?? $v->driver_name, 'driver_phone' => $driver ? $driver->worker->phone : $v->driver_phone,
                    'vendor_id' => $charges[$v->id]->vendor_id ?? null, 'hire_paise' => (int) ($charges[$v->id]->amount_paise ?? 0), 'hire_tax_paise' => (int) ($charges[$v->id]->tax_paise ?? 0)];
            })->all(),
            'crew' => $crew->whereNull('job_vehicle_id')->map(fn ($w) => ['worker_id' => $w->worker_id, 'name' => $w->worker->name, 'role' => $w->worker->role, 'phone' => $w->worker->phone,
                'from_date' => $w->from_date->toDateString(), 'to_date' => $w->to_date->toDateString(), 'days' => $w->days])->values()->all(),
        ];
    }

    /** Changes whenever the saved assignment changes, so nobody overwrites a colleague's work without seeing it. */
    public static function version(array $current): string
    {
        return sha1(json_encode($current));
    }

    /**
     * When each vehicle or person is taken by jobs that are not cancelled.
     * A delivered job frees them on the day of delivery. A vehicle that is still on the road stays taken, even after its planned last day.
     *
     * @return Collection of rows with id, move_id, number, status, from, until, late
     */
    public static function bookings(string $what, string $from, string $to, ?array $ids = null, ?int $exceptMove = null): Collection
    {
        [$table, $column] = $what === 'vehicle' ? ['job_vehicles', 'vehicle_id'] : ['job_workers', 'worker_id'];
        $travels = $what === 'vehicle' ? '1 = 1' : 'a.job_vehicle_id is not null';
        $late = "(m.delivered_at is null and m.status in ('loaded', 'in_transit') and a.to_date < ? and {$travels})";
        $today = today()->toDateString();

        return DB::query()->fromSub(DB::table("{$table} as a")->join('moves as m', 'm.id', '=', 'a.move_id')
            ->where('a.company_id', app(Tenant::class)->company()->id)->where('m.status', '!=', 'cancelled')->where('a.from_date', '<=', $to)
            ->when($ids !== null, fn ($q) => $q->whereIn("a.{$column}", $ids))->when($exceptMove, fn ($q, $v) => $q->where('a.move_id', '!=', $v))
            ->selectRaw("a.{$column} as id, a.move_id, a.from_date as `from`, m.number, m.status, m.lead_id, {$late} as late,
                case when m.delivered_at is not null then least(a.to_date, date(m.delivered_at)) when {$late} then ? else a.to_date end as until", [$today, $today, $today]), 'b')
            ->where('until', '>=', $from)->whereColumn('until', '>=', 'from')->orderBy('from')->orderBy('move_id')->get();
    }

    /**
     * Everything that is wrong with these rows. "strong" ones need a manager's reason; the others only inform.
     *
     * @return array<int, array{key: string, kind: string, text: string, strong: bool}>
     */
    public static function warnings(Move $move, array $vehicles, array $crew): array
    {
        if (in_array($move->status, self::DONE, true)) {
            return [];
        }
        $out = [];
        $say = function (string $key, string $kind, string $text, bool $strong = true) use (&$out) {
            $out[$key] = compact('key', 'kind', 'text', 'strong');
        };
        $people = $crew;
        foreach ($vehicles as $v) {
            if (! empty($v['driver_id'])) {
                $people[] = ['worker_id' => $v['driver_id'], 'from_date' => $v['from_date'], 'to_date' => $v['to_date'], 'drives' => true];
            }
        }
        $fleet = Vehicle::with('documents')->findMany(array_column($vehicles, 'vehicle_id'))->keyBy('id');
        $workers = Worker::findMany(array_column($people, 'worker_id'))->keyBy('id');
        $d = fn (string $date) => Carbon::parse($date)->format('j M');
        $days = fn (string $a, string $b) => $a === $b ? 'on '.$d($a) : 'from '.$d($a).' to '.$d($b);

        foreach (['vehicle' => [$vehicles, $fleet, 'number'], 'worker' => [$people, $workers, 'name']] as $what => [$rows, $names, $label]) {
            if (! $rows) {
                continue;
            }
            $ids = array_column($rows, $what.'_id');
            $busy = self::bookings($what, min(array_column($rows, 'from_date')), max(array_column($rows, 'to_date')), $ids, $move->id)->groupBy('id');
            foreach ($rows as $r) {
                foreach ($busy[$r[$what.'_id']] ?? [] as $b) {
                    if ($b->from > $r['to_date'] || $b->until < $r['from_date']) {
                        continue;
                    }
                    [$start, $end] = [max($b->from, $r['from_date']), min($b->until, $r['to_date'])];
                    $pair = min($b->move_id, $move->id).'-'.max($b->move_id, $move->id);
                    $name = $names[$r[$what.'_id']]->{$label};
                    // The same key from both jobs, so one answer settles it. Other days are a new question.
                    $say("clash:{$what}:{$r[$what.'_id']}:{$pair}:".($b->late ? 'late' : "{$start}:{$end}"), 'clash',
                        $b->late ? "{$name} is still out on job {$b->number}, which is not marked as delivered." : "{$name} is also on job {$b->number} ".$days($start, $end).'.');
                }
            }
        }

        foreach ($vehicles as $v) {
            $vehicle = $fleet[$v['vehicle_id']];
            foreach ($vehicle->documents as $doc) {
                if ($doc->expires_on && ($end = $doc->expires_on->toDateString()) < $v['to_date']) {
                    $say("paper:vehicle:{$vehicle->id}:{$doc->kind}:{$end}:{$move->id}", 'paper', VehicleDocument::KINDS[$doc->kind]." of {$vehicle->number} ".($end < today()->toDateString() ? 'expired on ' : 'ends before the trip does, on ').$doc->expires_on->format('j M Y').'.');
                }
            }
        }
        foreach ($people as $p) {
            $w = $workers[$p['worker_id']];
            if (! empty($p['drives']) && $w->licence_expires_on && ($end = $w->licence_expires_on->toDateString()) < $p['to_date']) {
                $say("paper:worker:{$w->id}:licence:{$end}:{$move->id}", 'paper', "Driving licence of {$w->name} ".($end < today()->toDateString() ? 'expired on ' : 'ends before the trip does, on ').$w->licence_expires_on->format('j M Y').'.');
            }
        }

        if ($fleet->isNotEmpty()) {
            $volume = self::volume($move);
            $weight = (float) $move->lrs()->sum('gross_weight_kg');
            foreach ([['capacity_cft', $volume, 'CFT', 'The survey'], ['capacity_kg', $weight, 'kg', 'The LR']] as [$column, $need, $unit, $from]) {
                $room = (float) $fleet->sum($column);
                if ($need > 0 && ! $fleet->contains($column, null) && $need > $room) {
                    $say("capacity:{$unit}:{$move->id}:".($need + 0).':'.($room + 0), 'capacity', "{$from} says ".($need + 0)." {$unit}, but ".($fleet->count() > 1 ? 'these vehicles hold ' : 'this vehicle holds ').($room + 0)." {$unit}.");
                } elseif ($need > 0 && $fleet->contains($column, null) && $unit === 'CFT') {
                    $say("size:{$move->id}", 'capacity', 'The size of '.$fleet->whereNull($column)->pluck('number')->join(', ').' is not filled in, so the space cannot be checked.', false);
                }
            }
        }

        [$first, $last] = self::span($move);
        if ($first) {
            foreach ([[$vehicles, 'vehicle_id', $fleet, 'number'], [$crew, 'worker_id', $workers, 'name']] as [$rows, $id, $names, $label]) {
                foreach ($rows as $r) {
                    if ($r['from_date'] < $first || $r['to_date'] > $last) {
                        $say("dates:{$id}:{$r[$id]}", 'dates', "{$names[$r[$id]]->{$label}} is booked ".$days($r['from_date'], $r['to_date']).', but the job is '.$days($first, $last).'.', false);
                    }
                }
            }
        }

        return array_values($out);
    }

    /** From the survey, or from the accepted quotation when there was no survey. */
    public static function volume(Move $move): float
    {
        return (float) (DB::table('surveys')->where(['company_id' => $move->company_id, 'lead_id' => $move->lead_id])->where('status', '!=', 'cancelled')->where('total_cft', '>', 0)->latest('id')->value('total_cft')
            ?? ($move->quotation_id ? DB::table('quotations')->where('id', $move->quotation_id)->value('total_cft') : 0));
    }

    /** Warnings with the reason a manager gave, if any. */
    public static function withReasons(array $warnings): array
    {
        $accepted = AcceptedWarning::whereIn('warning_key', array_column($warnings, 'key'))->with('user:id,name')->get()->keyBy('warning_key');

        return array_map(fn ($w) => [...$w, 'reason' => $accepted[$w['key']]->reason ?? null, 'by' => $accepted[$w['key']]->user->name ?? null], $warnings);
    }

    /**
     * Saves the whole assignment of a job. The chosen vehicles and people are locked first, so when two people
     * assign at once the second one sees the first one's booking as a clash and has to decide.
     */
    public static function save(Move $move, array $data, User $user): void
    {
        DB::transaction(function () use ($move, $data, $user) {
            $move = Move::lockForUpdate()->findOrFail($move->id);
            $drivers = array_filter(array_column($data['vehicles'], 'driver_id'));
            $fleet = Vehicle::whereKey(array_column($data['vehicles'], 'vehicle_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $workers = Worker::whereKey([...$drivers, ...array_column($data['crew'], 'worker_id')])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $before = self::current($move);
            if (! hash_equals(self::version($before), $data['version'])) {
                self::fail('version', 'Someone else changed this assignment while you had it open. Close this window and open it again to see their changes.');
            }
            $was = ['vehicles' => array_column($before['vehicles'], null, 'vehicle_id'), 'crew' => array_column($before['crew'], null, 'worker_id')];
            self::checkRows($data, $fleet, $workers, $was, $user);

            $open = array_filter(self::withReasons(self::warnings($move, $data['vehicles'], $data['crew'])), fn ($w) => $w['strong'] && $w['reason'] === null);
            if ($open) {
                self::accept($move, $open, $data, $user);
            }

            $keep = [];
            foreach ($data['vehicles'] as $v) {
                $driver = ! empty($v['driver_id']) ? $workers[$v['driver_id']] : null;
                $row = JobVehicle::updateOrCreate(['move_id' => $move->id, 'vehicle_id' => $v['vehicle_id']], ['from_date' => $v['from_date'], 'to_date' => $v['to_date'],
                    'driver_name' => $driver ? null : ($v['driver_name'] ?? null), 'driver_phone' => $driver ? null : ($v['driver_phone'] ?? null)]);
                $keep[$row->id] = $v;
            }
            // Workers who changed places on the job keep their row, and with it the day rate that was agreed.
            $people = $data['crew'];
            foreach ($keep as $id => $v) {
                if (! empty($v['driver_id'])) {
                    $people[] = ['worker_id' => $v['driver_id'], 'from_date' => $v['from_date'], 'to_date' => $v['to_date'], 'days' => $v['driver_days'] ?? null, 'job_vehicle_id' => $id];
                }
            }
            JobWorker::where('move_id', $move->id)->whereNotIn('worker_id', array_column($people, 'worker_id'))->delete();
            foreach ($people as $p) {
                $old = JobWorker::where(['move_id' => $move->id, 'worker_id' => $p['worker_id']])->first();
                $sameDates = $old && $old->from_date->toDateString() === $p['from_date'] && $old->to_date->toDateString() === $p['to_date'];
                $days = $user->seesAll() ? ($p['days'] ?? null) : ($sameDates ? $old->days : null);
                JobWorker::updateOrCreate(['move_id' => $move->id, 'worker_id' => $p['worker_id']], ['job_vehicle_id' => $p['job_vehicle_id'] ?? null, 'from_date' => $p['from_date'], 'to_date' => $p['to_date'],
                    'days' => $days ?? self::days($p['from_date'], $p['to_date']), ...($old ? [] : ['day_rate_paise' => $workers[$p['worker_id']]->day_rate_paise])]);
            }
            $gone = JobVehicle::where('move_id', $move->id)->whereNotIn('id', array_keys($keep))->get();
            VendorCharge::whereIn('job_vehicle_id', $gone->modelKeys())->whereNull('voided_at')->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => 'Vehicle taken off the job']);
            JobVehicle::whereKey($gone->modelKeys())->delete();
            if ($user->seesAll()) {
                foreach ($keep as $id => $v) {
                    self::hire($move, $id, $fleet[$v['vehicle_id']], $v, $user);
                }
            }

            $after = self::current($move);
            $move->update(self::columns($after) + array_fill_keys(array_keys(self::columns($before)), null));
            if ($after !== $before) {
                $text = collect($after['vehicles'])->map(fn ($v) => $v['number'].($v['driver_name'] ? " with {$v['driver_name']}" : ''))->merge(array_column($after['crew'], 'name'))->join(', ');
                $move->lead?->log('job', Str::limit($text ? "Assigned to job {$move->number}: {$text}" : "Vehicle and crew taken off job {$move->number}", 1000));
                AuditLog::record('assigned', $move, null, Str::limit("{$move->number}: ".($text ?: 'nobody'), 290));
            }
        }, 3);
    }

    private static function checkRows(array $data, Collection $fleet, Collection $workers, array $was, User $user): void
    {
        $seen = [];
        foreach ($data['vehicles'] as $i => $v) {
            $vehicle = $fleet[$v['vehicle_id']];
            if (! $vehicle->active && ! isset($was['vehicles'][$vehicle->id])) {
                self::fail("vehicles.{$i}.vehicle_id", "{$vehicle->number} is switched off.");
            }
            if (! empty($v['driver_id'])) {
                $seen[] = $v['driver_id'];
                if ($workers[$v['driver_id']]->role !== 'driver' && ! $workers[$v['driver_id']]->licence_number) {
                    self::fail("vehicles.{$i}.driver_id", $workers[$v['driver_id']]->name.' is not a driver. Add their licence number on the Workers page if they drive.');
                }
            }
        }
        foreach ([...$seen, ...array_column($data['crew'], 'worker_id')] as $id) {
            $known = isset($was['crew'][$id]) || in_array($id, array_column($was['vehicles'], 'driver_id'), true);
            if (! $workers[$id]->active && ! $known) {
                self::fail('crew', "{$workers[$id]->name} is switched off.");
            }
        }
        $all = [...$seen, ...array_column($data['crew'], 'worker_id')];
        if (count($all) !== count(array_unique($all))) {
            $twice = $workers[collect($all)->duplicates()->first()]->name;
            self::fail('crew', "{$twice} is on this job twice. A driver does not need to be in the crew as well.");
        }
        if (! $user->seesAll()) {
            foreach ($was['vehicles'] as $id => $v) {
                abort_if($v['hire_paise'] > 0 && ! $fleet->has($id), 403, "{$v['number']} has a hire amount, so only a manager can take it off this job.");
            }
        }
    }

    private static function accept(Move $move, array $open, array $data, User $user): void
    {
        $texts = implode("\n", array_column($open, 'text'));
        if (! $user->seesAll()) {
            self::fail('warnings', $texts."\nChoose something else, or ask a manager to assign this one.");
        }
        // Only what was on their screen counts. A clash that appeared a moment ago has to be shown first.
        if (array_diff(array_column($open, 'key'), $data['accept'] ?? [])) {
            self::fail('warnings', $texts);
        }
        if (trim($data['reason'] ?? '') === '') {
            self::fail('reason', 'Write why this is all right.');
        }
        foreach ($open as $w) {
            AcceptedWarning::create(['move_id' => $move->id, 'warning_key' => $w['key'], 'text' => mb_substr($w['text'], 0, 300), 'reason' => $data['reason'], 'user_id' => $user->id]);
            AuditLog::record('accepted a warning', $move, null, Str::limit("{$move->number}: {$w['text']} Reason: {$data['reason']}", 290));
        }
    }

    /** The agreed hire of a vehicle is what the company owes the transporter. */
    private static function hire(Move $move, int $jobVehicle, Vehicle $vehicle, array $v, User $user): void
    {
        $charge = VendorCharge::where('job_vehicle_id', $jobVehicle)->whereNull('voided_at')->first();
        $amount = ! empty($v['vendor_id']) ? (int) ($v['hire_paise'] ?? 0) : 0;
        $row = ['vendor_id' => $v['vendor_id'] ?? null, 'amount_paise' => $amount, 'tax_paise' => min($amount, (int) ($v['hire_tax_paise'] ?? 0))];
        if (! $amount) {
            $charge?->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => 'Hire amount removed']);
        } elseif ($charge) {
            $charge->update($row);
        } else {
            VendorCharge::create([...$row, 'move_id' => $move->id, 'job_vehicle_id' => $jobVehicle, 'description' => "Hire of {$vehicle->number}", 'charged_on' => $v['from_date'], 'recorded_by' => $user->id]);
        }
    }

    /** The job's own columns, which the LR, the packing list and other screens read. Only what the assignment decides. */
    public static function columns(array $current): array
    {
        $first = $current['vehicles'][0] ?? null;
        $driven = collect($current['vehicles'])->first(fn ($v) => $v['driver_name']);

        return ($first ? ['vehicle_number' => $first['number']] : [])
            + ($driven ? ['driver_name' => $driven['driver_name'], 'driver_phone' => $driven['driver_phone']] : [])
            + ($current['crew'] ? ['crew' => Str::limit(implode(', ', array_column($current['crew'], 'name')), 295)] : []);
    }

    /** Typed values must not replace what the assignment decides. */
    public static function keep(Move $move, array $data): array
    {
        return [...$data, ...self::columns(self::current($move))];
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
