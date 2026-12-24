<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\JobVehicle;
use App\Models\JobWorker;
use App\Models\TripAdvance;
use App\Models\TripExpense;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\Vendor;
use App\Models\Worker;
use App\Services\Assignments;
use App\Services\OperationsReminders;
use App\Services\PrivateFiles;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Vehicles with their papers, and the people who work on jobs. */
class FleetController extends Controller
{
    public function vehicles(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:60', 'show' => 'nullable|in:own,hired,papers,off']);
        $show = $f['show'] ?? null;
        $page = Vehicle::with(['documents', 'vendor:id,name'])->where('active', $show !== 'off')
            ->when(in_array($show, ['own', 'hired'], true), fn ($q) => $q->where('ownership', $show))
            ->when($show === 'papers', fn ($q) => $q->whereHas('documents', fn ($q) => $q->where('expires_on', '<=', today()->addDays(30))))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', 'like', $this->like(Vehicle::plate($v) ?: $v))->orWhere('type', 'like', $this->like($v))->orWhereHas('vendor', fn ($q) => $q->where('name', 'like', $this->like($v)))))
            ->orderBy('number')->paginate(25);
        $today = today()->toDateString();
        $now = Assignments::bookings('vehicle', $today, $today, array_column($page->items(), 'id'))->keyBy('id');

        return Inertia::render('Operations/Vehicles', [
            'filters' => (object) $f, 'vehicles' => $this->page($page, fn ($v) => [...$v->toArray(), 'job' => isset($now[$v->id]) ? ['id' => $now[$v->id]->move_id, 'number' => $now[$v->id]->number] : null]),
            'papers' => VehicleDocument::where('expires_on', '<=', today()->addDays(30))->whereHas('vehicle', fn ($q) => $q->where('active', true))->distinct()->count('vehicle_id'),
            'vendors' => Vendor::where('active', true)->orderBy('name')->get(['id', 'name']), 'reminder' => OperationsReminders::person()?->id, 'kinds' => VehicleDocument::KINDS,
        ]);
    }

    private function vehicleData(Request $request, ?Vehicle $vehicle = null): array
    {
        $request->merge(['number' => Vehicle::plate($request->string('number')->value())]);

        $data = $request->validate([
            'number' => ['required', 'string', 'between:4,15', Rule::unique('vehicles')->where('company_id', app(Tenant::class)->id())->ignore($vehicle?->id)], 'ownership' => 'required|in:own,hired', 'vendor_id' => ['nullable', $this->own('vendors')],
            'type' => 'required|string|max:40', 'capacity_cft' => 'nullable|numeric|between:1,99999', 'capacity_kg' => 'nullable|integer|between:1,100000', 'notes' => 'nullable|string|max:1000', 'active' => 'boolean',
        ], ['number.unique' => 'This vehicle is already in the list. It may be switched off.']);

        return $data['ownership'] === 'own' ? [...$data, 'vendor_id' => null] : $data;
    }

    public function storeVehicle(Request $request): RedirectResponse
    {
        $vehicle = Vehicle::create($this->vehicleData($request));

        return back()->with('success', "{$vehicle->number} added.");
    }

    public function updateVehicle(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $vehicle->update($this->vehicleData($request, $vehicle));

        return back()->with('success', "{$vehicle->number} saved.");
    }

    public function deleteVehicle(Vehicle $vehicle): RedirectResponse
    {
        abort_if(JobVehicle::where('vehicle_id', $vehicle->id)->exists(), 409, 'This vehicle was used on a job. Switch it off instead.');
        $files = $vehicle->documents()->whereNotNull('path')->pluck('path');
        $vehicle->delete();
        $files->each(fn ($path) => PrivateFiles::forget($path));

        return back()->with('success', "{$vehicle->number} deleted.");
    }

    public function saveDocument(Request $request, Vehicle $vehicle, string $kind): RedirectResponse
    {
        abort_unless(isset(VehicleDocument::KINDS[$kind]), 404);
        $data = $request->validate(['number' => 'nullable|string|max:60', 'expires_on' => 'nullable|date_format:Y-m-d|after:2000-01-01|before:2100-01-01', 'file' => 'nullable|'.PrivateFiles::RULE], ['file.mimetypes' => 'Use a photo or a PDF.']);
        $doc = VehicleDocument::firstOrNew(['vehicle_id' => $vehicle->id, 'kind' => $kind]);
        $old = $doc->path;
        $file = $request->file('file');
        unset($data['file']);
        $doc->fill([...$data, ...($file ? PrivateFiles::keep($file, "vehicles/{$vehicle->id}") : [])])->save();
        if ($file) {
            PrivateFiles::forget($old);
        }
        AuditLog::record('saved '.VehicleDocument::KINDS[$kind].' of', $vehicle, null, $vehicle->number.($doc->expires_on ? ', valid until '.$doc->expires_on->format('j M Y') : ''));

        return back()->with('success', VehicleDocument::KINDS[$kind].' saved.');
    }

    public function document(Vehicle $vehicle, string $kind): StreamedResponse
    {
        $doc = $vehicle->documents()->where('kind', $kind)->firstOrFail();

        return PrivateFiles::send($doc->path, "{$vehicle->number}-{$kind}".($doc->mime === 'image/jpeg' ? '.jpg' : '.pdf'), $doc->mime);
    }

    public function reminder(Request $request): RedirectResponse
    {
        $user = $request->validate(['user_id' => ['required', 'integer', $this->own('users')->where('active', true)->whereIn('role', ['admin', 'manager'])]])['user_id'];
        self::setting('reminder_user_id', (int) $user);

        return back()->with('success', 'Saved.');
    }

    /** Locks the company, so two people who save different settings do not undo each other. */
    public static function setting(string $key, mixed $value): void
    {
        DB::transaction(function () use ($key, $value) {
            $company = Company::lockForUpdate()->findOrFail(app(Tenant::class)->id());
            $settings = $company->settings ?? [];
            $settings['operations'] = [...($settings['operations'] ?? []), $key => $value];
            $company->update(['settings' => $settings]);
            app(Tenant::class)->set($company);
        });
    }

    public function workers(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:60', 'role' => ['nullable', Rule::in(array_keys(Worker::ROLES))], 'show' => 'nullable|in:off,licence']);
        $page = Worker::where('active', ($f['show'] ?? null) !== 'off')->when($f['role'] ?? null, fn ($q, $v) => $q->where('role', $v))
            ->when(($f['show'] ?? null) === 'licence', fn ($q) => $q->where('licence_expires_on', '<=', today()->addDays(30)))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('name', 'like', $this->like($v))->orWhere('phone', 'like', $this->like($v))))
            ->orderBy('name')->paginate(25);
        $today = today()->toDateString();
        $now = Assignments::bookings('worker', $today, $today, array_column($page->items(), 'id'))->keyBy('id');

        return Inertia::render('Operations/Workers', ['filters' => (object) $f, 'roles' => Worker::ROLES,
            'workers' => $this->page($page, fn ($w) => [...$w->toArray(), 'job' => isset($now[$w->id]) ? ['id' => $now[$w->id]->move_id, 'number' => $now[$w->id]->number] : null])]);
    }

    private function workerData(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:80', 'role' => ['required', Rule::in(array_keys(Worker::ROLES))], 'phone' => ['nullable', 'string', 'max:20', self::PHONE], 'licence_number' => 'nullable|string|max:30',
            'licence_expires_on' => 'nullable|date_format:Y-m-d|after:2000-01-01|before:2100-01-01', 'day_rate_paise' => 'required|integer|min:0|max:10000000', 'notes' => 'nullable|string|max:1000', 'active' => 'boolean'], ['phone.regex' => self::PHONE_WORDS]);
    }

    public function storeWorker(Request $request): RedirectResponse
    {
        $worker = Worker::create($this->workerData($request));

        return back()->with('success', "{$worker->name} added.");
    }

    public function updateWorker(Request $request, Worker $worker): RedirectResponse
    {
        $worker->update($this->workerData($request));

        return back()->with('success', "{$worker->name} saved.");
    }

    public function deleteWorker(Worker $worker): RedirectResponse
    {
        abort_if(JobWorker::where('worker_id', $worker->id)->exists() || TripAdvance::where('worker_id', $worker->id)->exists() || TripExpense::where('worker_id', $worker->id)->exists(), 409, 'This person worked on a job. Switch them off instead.');
        $worker->delete();

        return back()->with('success', "{$worker->name} deleted.");
    }
}
