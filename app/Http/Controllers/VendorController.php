<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Move;
use App\Models\Payment;
use App\Models\Vehicle;
use App\Models\Vendor;
use App\Models\VendorCharge;
use App\Models\VendorPayment;
use App\Services\VendorAccounts;
use App\Support\India;
use App\Support\Once;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Transporters and contractors, what they are owed and what was paid. For managers only. */
class VendorController extends Controller
{
    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'kind' => ['nullable', Rule::in(array_keys(Vendor::KINDS))], 'show' => 'nullable|in:due,off']);
        $show = $f['show'] ?? null;
        $totals = VendorAccounts::totals('vendor_id');
        $page = Vendor::when($show !== 'due', fn ($q) => $q->where('active', $show !== 'off'))->when($show === 'due', fn ($q) => $q->whereKey($totals->filter(fn ($t) => $t['left'] > 0)->keys()))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('name', 'like', $this->like($v))->orWhere('contact_name', 'like', $this->like($v))->orWhere('phone', 'like', $this->like($v))))
            ->orderBy('name')->paginate(25);

        return Inertia::render('Operations/Vendors', ['filters' => (object) $f, 'kinds' => Vendor::KINDS, 'due' => $totals->sum(fn ($t) => max(0, $t['left'])),
            'vendors' => $this->page($page, fn ($v) => [...$v->only('id', 'name', 'kind', 'contact_name', 'phone', 'active'), ...($totals[$v->id] ?? ['owed' => 0, 'paid' => 0, 'left' => 0])])]);
    }

    private function data(Request $request, ?Vendor $vendor = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('vendors')->where('company_id', app(Tenant::class)->id())->ignore($vendor?->id)], 'kind' => ['required', Rule::in(array_keys(Vendor::KINDS))],
            'contact_name' => 'nullable|string|max:120', 'phone' => ['nullable', 'string', 'max:20', self::PHONE], 'email' => 'nullable|email|max:255', 'address' => 'nullable|string|max:400', 'gstin' => ['nullable', 'regex:'.India::GSTIN], 'notes' => 'nullable|string|max:1000', 'active' => 'boolean',
            'bank' => 'array', 'bank.*' => 'nullable|string|max:120',
        ], ['name.unique' => 'A vendor with this name is already in the list.', 'phone.regex' => self::PHONE_WORDS, 'gstin.regex' => 'This GSTIN does not look right. It has 15 letters and digits.']);
        if (array_key_exists('bank', $data)) {
            $data['bank_details'] = collect($data['bank'])->only('holder', 'account', 'ifsc', 'bank', 'upi')->filter()->all() ?: null;
            unset($data['bank']);
        }

        return $data;
    }

    public function store(Request $request): RedirectResponse
    {
        $vendor = Vendor::create($this->data($request));

        return back()->with('success', "{$vendor->name} added.");
    }

    public function update(Request $request, Vendor $vendor): RedirectResponse
    {
        $before = $vendor->bank_details;
        $vendor->update($this->data($request, $vendor));
        if ($before != $vendor->bank_details) {
            AuditLog::record('changed the bank details of', $vendor);
        }

        return back()->with('success', 'Vendor saved.');
    }

    public function destroy(Vendor $vendor): RedirectResponse
    {
        $used = VendorCharge::where('vendor_id', $vendor->id)->exists() || VendorPayment::where('vendor_id', $vendor->id)->exists() || VendorAccounts::paidOnTrips()->where('vendor_id', $vendor->id)->exists()
            || Vehicle::where('vendor_id', $vendor->id)->exists() || DB::table('material_entries')->where('vendor_id', $vendor->id)->exists() || DB::table('trip_expenses')->where('vendor_id', $vendor->id)->exists();
        abort_if($used, 409, 'This vendor has vehicles, bills or payments. Switch it off instead.');
        $vendor->delete();

        return redirect('/vendors')->with('success', "{$vendor->name} deleted.");
    }

    public function show(Vendor $vendor): Response
    {
        $one = fn ($q) => $q->where('vendor_id', $vendor->id);
        $jobs = VendorAccounts::totals('move_id', $one);
        $names = Move::whereKey($jobs->keys())->pluck('number', 'id');
        $part = fn ($query, string $kind, string $date, string $text, string $extra) => $one($query)->toBase()->selectRaw("id, '{$kind}' as kind, move_id, amount_paise, {$date} as day, {$text} as text, {$extra}");
        $charges = $part(VendorCharge::query(), 'charge', 'charged_on', 'description', 'bill_number as reference, null as mode, voided_at, void_reason, (job_vehicle_id is not null or material_entry_id is not null) as linked');
        $list = DB::query()->fromSub($charges->unionAll($part(VendorPayment::query(), 'payment', 'paid_on', 'notes', 'reference, mode, voided_at, void_reason, 0'))
            ->unionAll($part(VendorAccounts::paidOnTrips(), 'trip', 'spent_on', 'notes', 'null, mode, null, null, 1')), 'l')->orderByDesc('day')->orderByDesc('id')->paginate(30);

        return Inertia::render('Operations/Vendor', [
            'vendor' => [...$vendor->toArray(), 'bank' => $vendor->bank_details ?? (object) []], 'kinds' => Vendor::KINDS,
            'totals' => VendorAccounts::totals('vendor_id', $one)[$vendor->id] ?? ['owed' => 0, 'paid' => 0, 'left' => 0],
            // Jobs with money still open come first; a vendor used for years has many finished ones.
            'jobs' => $jobs->map(fn ($t, $id) => [...$t, 'id' => $id ?: null, 'number' => $names[$id] ?? null])->sortByDesc(fn ($t) => [$t['left'] !== 0, $t['id']])->take(60)->values(),
            'entries' => $this->page($list, fn ($e) => [...(array) $e, 'linked' => (bool) $e->linked, 'amount_paise' => (int) $e->amount_paise, 'number' => $names[$e->move_id] ?? (string) ($e->move_id ? Move::whereKey($e->move_id)->value('number') : '')]),
            'vehicles' => Vehicle::where(['vendor_id' => $vendor->id, 'active' => true])->orderBy('number')->get(['id', 'number', 'type']),
        ]);
    }

    public function charge(Request $request, Vendor $vendor): RedirectResponse
    {
        $data = $request->validate(['move_id' => ['nullable', $this->own('moves')], 'description' => 'required|string|max:200', 'amount_paise' => 'required|integer|min:100|max:99999999999', 'tax_paise' => 'nullable|integer|min:0|lte:amount_paise',
            'bill_number' => 'nullable|string|max:40', 'charged_on' => 'required|date_format:Y-m-d', 'request_key' => Once::RULE], ['tax_paise.lte' => 'The GST cannot be more than the amount.']);
        Once::run(function () use ($vendor, $data, $request) {
            DB::transaction(function () use ($vendor, $data, $request) {
                VendorCharge::create([...$data, 'tax_paise' => $data['tax_paise'] ?? 0, 'vendor_id' => $vendor->id, 'recorded_by' => $request->user()->id]);
                AuditLog::record('added a cost from', $vendor, null, "{$vendor->name}: ".India::money($data['amount_paise']));
            });
        });

        return back()->with('success', 'Cost added.');
    }

    public function pay(Request $request, Vendor $vendor): RedirectResponse
    {
        $data = $request->validate(['move_id' => ['nullable', $this->own('moves')], 'amount_paise' => 'required|integer|min:100|max:99999999999', 'mode' => ['required', Rule::in(Payment::MODES)], 'reference' => 'nullable|string|max:80',
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'notes' => 'nullable|string|max:300', 'request_key' => Once::RULE]);
        // The same form sent again would fail the balance check, so look for it first.
        if (empty($data['request_key']) || VendorPayment::where('request_key', $data['request_key'])->doesntExist()) {
            Once::run(function () use ($vendor, $data, $request) {
                VendorAccounts::pay($vendor, $data, $request->user());
                AuditLog::record('recorded a payment to', $vendor, null, "{$vendor->name}: ".India::money($data['amount_paise']));
            });
        }

        return back()->with('success', 'Payment saved.');
    }

    public function cancelCharge(Request $request, VendorCharge $charge): RedirectResponse
    {
        abort_if($charge->job_vehicle_id !== null, 409, 'This is the hire of a vehicle. Change it under Vehicle and crew on the job.');
        abort_if($charge->material_entry_id !== null, 409, 'This came from a purchase of packing material. Cancel the purchase on the Materials page.');

        return $this->void($request, $charge, 'cost');
    }

    public function cancelPayment(Request $request, VendorPayment $payment): RedirectResponse
    {
        return $this->void($request, $payment, 'payment');
    }

    private function void(Request $request, VendorCharge|VendorPayment $entry, string $what): RedirectResponse
    {
        $reason = $request->validate(['reason' => 'required|string|max:200'])['reason'];
        $done = $entry->newQuery()->whereKey($entry->id)->whereNull('voided_at')->update(['voided_at' => now(), 'voided_by' => $request->user()->id, 'void_reason' => $reason]);
        if (! $done) {
            throw ValidationException::withMessages(['reason' => 'This entry is already cancelled.']);
        }
        AuditLog::record("cancelled a {$what} of", $entry->vendor, null, "{$entry->vendor->name}: ".India::money($entry->amount_paise).", {$reason}");

        return back()->with('success', 'Entry cancelled.');
    }
}
