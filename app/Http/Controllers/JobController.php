<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Lr;
use App\Models\Move;
use App\Models\PackingItem;
use App\Services\Assignments;
use App\Services\Billing;
use App\Services\Leads;
use App\Services\Moving;
use App\Services\Numbers;
use App\Services\Pdf;
use App\Support\India;
use App\Support\Slots;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class JobController extends Controller
{
    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(Move::STATUSES)], 'branch' => 'nullable|integer']);
        $page = $this->visible(Move::query())->with('lead:id,name,phone,pickup_city,drop_city')
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['branch'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', 'like', $this->like($v))->orWhere('vehicle_number', 'like', $this->like($v))
                ->orWhereHas('lead', fn ($q) => $q->where('name', 'like', $this->like($v)))))
            ->orderByRaw("status in ('closed', 'cancelled')")->orderByRaw('loading_date is null')->orderBy('loading_date')->paginate(25);

        return Inertia::render('Jobs/Index', ['filters' => (object) $f, 'jobs' => $this->page($page, fn ($m) => $m->toArray())]);
    }

    /** A booking taken without a written quotation. */
    public function store(Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $move = DB::transaction(function () use ($lead) {
            $lead = Lead::lockForUpdate()->findOrFail($lead->id);
            // Pressed twice: the job is already there.
            if ($open = $lead->moves()->where('status', '!=', 'cancelled')->latest('id')->first()) {
                return $open;
            }
            $move = Move::create(['lead_id' => $lead->id, 'number' => Numbers::next('job'), 'loading_date' => $lead->move_date]);
            Leads::reach($lead, 'booked');
            $lead->log('job', "Job {$move->number} created");

            return $move;
        });

        return redirect("/jobs/{$move->id}");
    }

    public function show(Move $move): Response
    {
        $lead = $this->allow($move->lead);
        $company = app(Tenant::class)->company();
        $survey = $lead->surveys()->with('items')->where('total_cft', '>', 0)->latest('id')->first();

        return Inertia::render('Jobs/Show', [
            'job' => $move->load(['packingItems', 'lrs', 'quotation:id,number,version,total_paise,advance_paise']),
            'lead' => $lead->only('id', 'number', 'name', 'phone', 'email', 'pickup_city', 'drop_city') + ['from' => $lead->address('pickup'), 'to' => $lead->address('drop')],
            'extras' => (object) Slots::data('Job', $move),
            'surveyItems' => $survey?->items->map(fn ($i) => $i->only('room', 'name', 'qty'))->values() ?? [],
            'invoices' => $move->invoices()->latest('id')->get()->map(fn ($i) => $i->only('id', 'number', 'type', 'total_paise', 'balance_paise', 'issue_date') + ['pay_status' => $i->paymentStatus()]),
            'received' => (int) $lead->payments()->whereNull('voided_at')->sum(DB::raw("case when kind = 'refund' then -1 * cast(amount_paise as signed) else cast(amount_paise as signed) end")),
            'unallocated' => Billing::unallocated($lead->id),
            'lrDefaults' => ['consignor_name' => $lead->name, 'consignor_phone' => $lead->phone, 'consignor_address' => $lead->address('pickup'), 'consignee_name' => $lead->name,
                'consignee_phone' => $lead->phone, 'consignee_address' => $lead->address('drop'), 'origin' => $lead->pickup_city, 'destination' => $lead->drop_city,
                'company_gstin' => $company->gstin],
        ]);
    }

    public function update(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        // An old number that the form only sends back must not stop other changes.
        $phone = $request->input('driver_phone') === $move->driver_phone ? 'string' : self::PHONE;
        // The vehicle, driver and crew come from the assignment when there is one.
        $move->update(Assignments::keep($move, $request->validate(['packing_date' => 'nullable|date|'.self::DAY, 'loading_date' => 'nullable|date|after_or_equal:packing_date|'.self::DAY, 'delivery_date' => 'nullable|date|after_or_equal:loading_date|'.self::DAY,
            'vehicle_number' => 'nullable|string|max:15', 'driver_name' => 'nullable|string|max:80', 'driver_phone' => ['nullable', 'string', 'max:20', $phone], 'crew' => 'nullable|string|max:300', 'instructions' => 'nullable|string|max:3000'], ['driver_phone.regex' => self::PHONE_WORDS])));

        return back()->with('success', 'Job saved.');
    }

    public function status(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $status = $request->validate(['status' => ['required', Rule::in(Move::STATUSES)]])['status'];
        abort_if($move->status === 'cancelled' && ! $request->user()->seesAll(), 403, 'Only a manager can open a cancelled job again.');
        if ($status === 'cancelled') {
            abort_unless($request->user()->seesAll(), 403, 'Only a manager can cancel a job.');
            if ($move->invoices()->where('status', 'issued')->where('type', 'invoice')->get()->contains(fn ($i) => $i->total_paise > $i->creditedPaise())) {
                return back()->with('error', 'This job has an issued invoice. Issue a credit note for it first.');
            }
        }
        Moving::setStatus($move, $status);

        return back();
    }

    public function packing(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $items = $request->validate(['items' => 'present|array|max:500', 'items.*.contents' => 'required|string|max:200', 'items.*.qty' => 'required|integer|between:1,999', 'items.*.material' => 'nullable|string|max:80',
            'items.*.condition' => 'nullable|string|max:120', 'items.*.loaded' => 'boolean', 'items.*.delivered' => 'boolean',
            'items.*.id' => 'nullable|integer', 'items.*.updated_at' => 'nullable|date'], ['items.*.contents.required' => 'Every package needs its contents.'])['items'];
        DB::transaction(function () use ($move, $items) {
            $old = $move->packingItems()->lockForUpdate()->get()->keyBy('id');
            foreach (array_values($items) as $i => $item) {
                $data = [...collect($item)->only(['contents', 'qty', 'material', 'condition', 'loaded', 'delivered'])->all(), 'position' => $i + 1];
                if (! $row = $old->pull($item['id'] ?? 0)) {
                    PackingItem::create([...$data, 'move_id' => $move->id]);

                    continue;
                }
                // The crew ticks packages on the phone. A page that was opened before that must not undo their ticks.
                if (isset($item['updated_at']) && $row->updated_at->gt(Carbon::parse($item['updated_at']))) {
                    unset($data['loaded'], $data['delivered']);
                }
                $row->update($data);
            }
            PackingItem::whereKey($old->keys())->delete();
        });

        AuditLog::record('saved packing list', $move, null, "{$move->number}: ".count($items).' packages');

        return back()->with('success', 'Packing list saved.');
    }

    public function packingPdf(Move $move): HttpResponse
    {
        $this->allow($move->lead);

        return Pdf::response('pdf.packing', ['job' => $move->load('packingItems', 'lead'), 'title' => 'Packing list '.$move->number]);
    }

    private function lrData(Request $request): array
    {
        $gstin = ['nullable', 'regex:'.India::GSTIN];

        return $request->validate([
            'issue_date' => 'required|date|'.self::DAY, 'consignor_name' => 'required|string|max:120', 'consignor_phone' => 'nullable|string|max:20', 'consignor_address' => 'nullable|string|max:400', 'consignor_gstin' => $gstin,
            'consignee_name' => 'required|string|max:120', 'consignee_phone' => 'nullable|string|max:20', 'consignee_address' => 'nullable|string|max:400', 'consignee_gstin' => $gstin,
            'origin' => 'required|string|max:120', 'destination' => 'required|string|max:120', 'vehicle_number' => 'required|string|max:15', 'driver_name' => 'nullable|string|max:80', 'driver_phone' => 'nullable|string|max:20',
            'packages' => 'required|integer|between:1,99999', 'goods_description' => 'required|string|max:400', 'gross_weight_kg' => 'required|numeric|between:0.01,99999',
            'freight_terms' => ['required', Rule::in(['paid', 'to_pay', 'billed'])], 'freight_paise' => 'required|integer|min:0|max:99999999999', 'declared_value_paise' => 'required|integer|min:0|max:99999999999',
            'risk' => ['required', Rule::in(['owner', 'carrier'])], 'tax_payable_by' => ['required', Rule::in(['consignor', 'consignee', 'transporter', 'exempt'])], 'tax_payer_gstin' => $gstin,
            'invoice_number' => 'nullable|string|max:40', 'eway_bill' => 'nullable|string|max:20', 'demurrage' => 'nullable|string|max:200', 'remarks' => 'nullable|string|max:400',
        ], ['*.regex' => 'This GSTIN does not look right. It has 15 letters and digits.', 'gross_weight_kg.*' => 'Fill in the gross weight in kg.', 'packages.*' => 'Fill in the number of packages.']);
    }

    public function storeLr(Request $request, Move $move): RedirectResponse
    {
        $lead = $this->allow($move->lead);
        $data = $this->lrData($request);
        DB::transaction(function () use ($data, $move, $lead) {
            $lr = Lr::create([...$data, 'move_id' => $move->id, 'number' => Numbers::next('lr', new \DateTimeImmutable($data['issue_date']))]);
            $lead->log('job', "LR {$lr->number} made");
        });

        return back()->with('success', 'LR saved.');
    }

    public function updateLr(Request $request, Lr $lr): RedirectResponse
    {
        $this->allow($lr->move->lead);
        abort_if(in_array($lr->move->status, ['delivered', 'closed'], true) && ! $request->user()->seesAll(), 403, 'Only a manager can change an LR after delivery.');
        $lr->update($this->lrData($request));

        return back()->with('success', 'LR saved.');
    }

    public function lrPdf(Lr $lr): HttpResponse
    {
        $this->allow($lr->move->lead);

        return Pdf::response('pdf.lr', ['lr' => $lr, 'title' => 'LR '.$lr->number]);
    }
}
