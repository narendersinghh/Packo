<?php

namespace App\Http\Controllers;

use App\Models\JobVehicle;
use App\Models\JobWorker;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Vehicle;
use App\Models\Vendor;
use App\Models\VendorCharge;
use App\Models\Worker;
use App\Services\Assignments;
use App\Services\Pdf;
use App\Services\VendorAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssignmentController extends Controller
{
    /** Everything the assignment window needs, loaded when it opens so the job page stays light. */
    public function options(Move $move): JsonResponse
    {
        $this->allow($move->lead);
        $manage = auth()->user()->seesAll();
        $current = Assignments::current($move);
        [$from, $to] = Assignments::span($move);
        $around = [Carbon::parse($from ?? today())->subDays(30)->toDateString(), Carbon::parse($to ?? today())->addDays(90)->toDateString()];
        $busy = fn (string $what) => (object) Assignments::bookings($what, $around[0], $around[1], null, $move->id)->groupBy('id')->map(fn ($rows) => $rows->map(fn ($b) => [$b->from, $b->until])->values())->all();

        return response()->json([
            ...$this->forUser($current, $manage), 'version' => Assignments::version($current), 'span' => [$from, $to], 'volume' => Assignments::volume($move),
            'vehicleList' => Vehicle::where(fn ($q) => $q->where('active', true)->orWhereIn('id', array_column($current['vehicles'], 'vehicle_id')))->orderBy('ownership', 'desc')->orderBy('number')
                ->get($manage ? ['id', 'number', 'type', 'ownership', 'capacity_cft', 'vendor_id'] : ['id', 'number', 'type', 'ownership', 'capacity_cft']),
            'workerList' => Worker::where(fn ($q) => $q->where('active', true)->orWhereIn('id', JobWorker::where('move_id', $move->id)->select('worker_id')))->orderBy('name')
                ->get(['id', 'name', 'role', 'licence_number'])->map(fn ($w) => [...$w->only('id', 'name', 'role'), 'drives' => $w->role === 'driver' || $w->licence_number !== null]),
            'vendorList' => $manage ? Vendor::where(fn ($q) => $q->where('active', true)->orWhereIn('id', array_filter(array_column($current['vehicles'], 'vendor_id'))))->orderBy('name')->get(['id', 'name', 'kind']) : [],
            'busy' => ['vehicle' => $busy('vehicle'), 'worker' => $busy('worker')],
        ]);
    }

    /** Vendors, hire amounts and paid days are for managers only. */
    public static function forUser(array $current, bool $manage): array
    {
        if ($manage) {
            return $current;
        }
        $hide = fn (array $rows) => array_map(fn ($r) => array_diff_key($r, array_flip(['vendor_id', 'hire_paise', 'hire_tax_paise', 'driver_days', 'days'])), $rows);

        return ['vehicles' => $hide($current['vehicles']), 'crew' => $hide($current['crew'])];
    }

    private function rows(Request $request, array $more = []): array
    {
        $date = 'required|date_format:Y-m-d';
        $data = $request->validate([
            'vehicles' => 'present|array|max:20', 'vehicles.*.vehicle_id' => ['required', 'integer', 'distinct', $this->own('vehicles')], 'vehicles.*.from_date' => $date, 'vehicles.*.to_date' => $date.'|after_or_equal:vehicles.*.from_date',
            'vehicles.*.driver_id' => ['nullable', 'integer', $this->own('workers')], 'vehicles.*.driver_name' => 'nullable|string|max:80', 'vehicles.*.driver_phone' => ['nullable', 'string', 'max:20', self::PHONE], 'vehicles.*.driver_days' => 'nullable|numeric|between:0,365',
            'vehicles.*.vendor_id' => ['nullable', 'integer', $this->own('vendors')], 'vehicles.*.hire_paise' => 'nullable|integer|min:0|max:99999999999', 'vehicles.*.hire_tax_paise' => 'nullable|integer|min:0|lte:vehicles.*.hire_paise',
            'crew' => 'present|array|max:60', 'crew.*.worker_id' => ['required', 'integer', 'distinct', $this->own('workers')], 'crew.*.from_date' => $date, 'crew.*.to_date' => $date.'|after_or_equal:crew.*.from_date', 'crew.*.days' => 'nullable|numeric|between:0,365',
            ...$more,
        ], ['vehicles.*.driver_phone.regex' => 'The phone of the driver needs at least 10 digits.', 'vehicles.*.vehicle_id.required' => 'Choose a vehicle in every row.', 'vehicles.*.vehicle_id.distinct' => 'The same vehicle is in the list twice.', 'crew.*.worker_id.required' => 'Choose a person in every row.', 'crew.*.worker_id.distinct' => 'The same person is in the crew twice.',
            '*.*.from_date.*' => 'Fill in the first day of every row.', '*.*.to_date.after_or_equal' => 'The last day must be on or after the first day.', '*.*.to_date.*' => 'Fill in the last day of every row.', 'vehicles.*.hire_tax_paise.lte' => 'The GST cannot be more than the hire amount.']);
        foreach (['vehicles', 'crew'] as $list) {
            $data[$list] = array_values($data[$list]);
        }
        foreach ($data['vehicles'] as $i => $v) {
            $data['vehicles'][$i] = [...$v, 'vehicle_id' => (int) $v['vehicle_id'], 'driver_id' => (int) ($v['driver_id'] ?? 0) ?: null];
            if ($request->user()->seesAll() && ! empty($v['hire_paise']) && empty($v['vendor_id'])) {
                $this->refuse("vehicles.{$i}.vendor_id", 'Choose who the hire amount is owed to.');
            }
        }
        foreach ($data['crew'] as $i => $w) {
            $data['crew'][$i]['worker_id'] = (int) $w['worker_id'];
        }

        return $data;
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function check(Request $request, Move $move): JsonResponse
    {
        $this->allow($move->lead);
        $data = $this->rows($request);

        return response()->json(['warnings' => Assignments::withReasons(Assignments::warnings($move, $data['vehicles'], $data['crew']))]);
    }

    public function save(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $data = $this->rows($request, ['version' => 'required|string|size:40', 'accept' => 'array|max:200', 'accept.*' => 'string|max:120', 'reason' => 'nullable|string|max:300']);
        Assignments::save($move, $data, $request->user());

        return back()->with('success', 'Vehicle and crew saved.');
    }

    public function loadingSlip(Move $move): HttpResponse
    {
        $this->allow($move->lead);

        return Pdf::response('pdf.loading-slip', ['job' => $move->load('packingItems', 'lead', 'lrs'), 'plan' => Assignments::current($move), 'volume' => Assignments::volume($move),
            'items' => $move->packingItems->isEmpty() ? ($move->lead->surveys()->with('items')->where('total_cft', '>', 0)->where('status', '!=', 'cancelled')->latest('id')->first()->items ?? collect()) : collect(), 'title' => 'Loading slip '.$move->number]);
    }

    public function hireSlip(JobVehicle $jobVehicle): HttpResponse
    {
        $charge = VendorCharge::where('job_vehicle_id', $jobVehicle->id)->whereNull('voided_at')->with('vendor')->first();
        abort_unless($charge !== null, 404);
        $move = $jobVehicle->move()->with('lead')->first();
        $row = collect(Assignments::current($move)['vehicles'])->firstWhere('id', $jobVehicle->id);
        $all = VendorAccounts::totals('vendor_id', fn ($q) => $q->where(['vendor_id' => $charge->vendor_id, 'move_id' => $move->id]))[$charge->vendor_id];

        return Pdf::response('pdf.hire-slip', ['job' => $move, 'row' => $row, 'vehicle' => $jobVehicle->vehicle, 'charge' => $charge, 'account' => $all, 'title' => "Vehicle hire slip {$move->number} {$row['number']}"]);
    }

    /** Vehicles and people by day. Sales staff see that something is taken, but not for whose customer. */
    public function board(Request $request): Response
    {
        $f = $request->validate(['view' => 'nullable|in:week,day', 'by' => 'nullable|in:vehicle,worker', 'date' => 'nullable|date_format:Y-m-d|after:2000-01-01|before:2100-01-01']);
        [$view, $by, $day] = [$f['view'] ?? 'week', $f['by'] ?? 'vehicle', Carbon::parse($f['date'] ?? today())];
        $from = $view === 'week' ? $day->copy()->startOfWeek(Carbon::MONDAY) : $day;
        $to = $view === 'week' ? $from->copy()->addDays(6) : $day;
        [$a, $b] = [$from->toDateString(), $to->toDateString()];
        $user = $request->user();

        $bookings = Assignments::bookings($by, $a, $b);
        $leads = Lead::withTrashed()->visibleTo($user)->whereKey($bookings->pluck('lead_id')->unique())->get(['id', 'name', 'pickup_city', 'drop_city'])->keyBy('id');
        $route = fn ($l) => implode(' to ', array_filter([$l?->pickup_city, $l?->drop_city]));
        $busyIds = $bookings->pluck('id')->unique();
        // Only an end before the last day on the board.
        $ending = fn ($day) => $day && $day->toDateString() < $b ? $day->toDateString() : null;
        $rows = $by === 'vehicle'
            ? Vehicle::where(fn ($q) => $q->where('active', true)->orWhereIn('id', $busyIds))->with('documents')->orderBy('ownership', 'desc')->orderBy('number')->get()->map(fn ($v) => ['id' => $v->id, 'name' => $v->number,
                'detail' => implode(', ', array_filter([$v->type, $v->capacity_cft ? ($v->capacity_cft + 0).' CFT' : null, $v->ownership === 'hired' ? 'hired' : null])), 'ends' => $ending($v->documents->min('expires_on'))])
            : Worker::where(fn ($q) => $q->where('active', true)->orWhereIn('id', $busyIds))->orderBy('role')->orderBy('name')->get()->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'detail' => Worker::ROLES[$w->role], 'phone' => $w->phone,
                'ends' => $w->role === 'driver' ? $ending($w->licence_expires_on) : null]);

        // Jobs that load in these days and still miss something.
        $jobs = $this->visible(Move::query())->whereIn('status', ['booked', 'packing'])->whereBetween('loading_date', [$a, $b])->with('lead:id,name,pickup_city,drop_city')->orderBy('loading_date')->limit(200)
            ->get(['id', 'lead_id', 'number', 'loading_date', 'vehicle_number', 'driver_name', 'crew']);
        $vehicles = JobVehicle::whereIn('move_id', $jobs->modelKeys())->pluck('move_id')->flip();

        return Inertia::render('Operations/Dispatch', [
            'view' => $view, 'by' => $by, 'date' => $day->toDateString(), 'from' => $a, 'to' => $b, 'rows' => $rows->values(),
            'bookings' => $bookings->map(fn ($x) => ['id' => $x->id, 'from' => $x->from, 'until' => $x->until, 'late' => (bool) $x->late, 'move' => $x->move_id,
                'job' => isset($leads[$x->lead_id]) ? ['number' => $x->number, 'status' => $x->status, 'customer' => $leads[$x->lead_id]->name, 'route' => $route($leads[$x->lead_id])] : null]),
            'open' => $jobs->map(fn ($m) => ['id' => $m->id, 'number' => $m->number, 'date' => $m->loading_date->toDateString(), 'customer' => $m->lead?->name, 'route' => $route($m->lead),
                'typed' => ! isset($vehicles[$m->id]) && $m->vehicle_number ? $m->vehicle_number : null,
                'missing' => array_keys(array_filter(['vehicle' => ! isset($vehicles[$m->id]), 'driver' => ! $m->driver_name, 'crew' => ! $m->crew]))])->filter(fn ($m) => $m['missing'])->values(),
            'undated' => $this->visible(Move::query())->whereIn('status', ['booked', 'packing'])->whereNull('loading_date')->count(),
        ]);
    }
}
