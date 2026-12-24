<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\Move;
use App\Services\JobClaims;
use App\Services\JobPhotos;
use App\Support\India;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ClaimController extends Controller
{
    /** Which step may follow which. Everything after "checking" is decided by a manager. */
    private const NEXT = ['new' => ['checking', 'approved', 'rejected'], 'checking' => ['approved', 'rejected'], 'approved' => ['settled', 'checking'], 'rejected' => ['checking'], 'settled' => ['approved']];

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(['open', ...Claim::STATUSES])], 'source' => ['nullable', Rule::in(Claim::SOURCES)]]);
        $page = $this->visible(Claim::query())->with(['lead:id,name,phone', 'move:id,number'])
            ->when($f['status'] ?? null, fn ($q, $v) => $q->whereIn('status', $v === 'open' ? ['new', 'checking', 'approved'] : [$v]))->when($f['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', 'like', $this->like($v))->orWhereHas('lead', fn ($q) => $q->where('name', 'like', $this->like($v)))->orWhereHas('move', fn ($q) => $q->where('number', 'like', $this->like($v)))))
            ->latest('id')->paginate(25, ['id', 'lead_id', 'move_id', 'number', 'source', 'status', 'items', 'claimed_paise', 'settled_paise', 'created_at']);
        $all = fn () => $this->visible(Claim::query());

        return Inertia::render('Claims/Index', ['filters' => (object) $f, 'claims' => $this->page($page, fn ($c) => $c->toArray()), 'summary' => [
            'open' => $all()->whereIn('status', ['new', 'checking'])->count(), 'asked' => (int) $all()->whereIn('status', ['new', 'checking'])->sum('claimed_paise'), 'to_pay' => (int) $all()->where('status', 'approved')->sum('settled_paise')]]);
    }

    public function store(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $data = $request->validate(JobClaims::rules(), JobClaims::MESSAGES);
        $claim = JobClaims::report($move, $data, 'staff', $request->user()->name);

        return redirect("/claims/{$claim->id}")->with('success', "Claim {$claim->number} saved. Add photos below.");
    }

    public function show(Claim $claim): Response
    {
        $lead = $this->allow($claim->lead);

        return Inertia::render('Claims/Show', ['claim' => $claim->load(['decider:id,name', 'photos:id,claim_id,source,created_at', 'move:id,number'])->makeHidden('client_key'), 'lead' => $lead->only('id', 'name', 'phone'), 'next' => self::NEXT[$claim->status]]);
    }

    public function update(Request $request, Claim $claim): RedirectResponse
    {
        $this->allow($claim->lead);
        $data = $request->validate(JobClaims::rules(), JobClaims::MESSAGES);
        DB::transaction(function () use ($claim, $data) {
            $claim = Claim::lockForUpdate()->findOrFail($claim->id);
            abort_unless(in_array($claim->status, ['new', 'checking'], true), 409, 'This claim is already decided.');
            $claim->update(JobClaims::fields($data));
        });

        return back()->with('success', 'Claim saved.');
    }

    public function status(Request $request, Claim $claim): RedirectResponse
    {
        $lead = $this->allow($claim->lead);
        $data = $request->validate(['status' => ['required', Rule::in(Claim::STATUSES)], 'settled_paise' => ['nullable', Rule::requiredIf($request->input('status') === 'approved' && $claim->status !== 'settled'), 'integer', 'min:1', 'max:99999999999'], 'decision_note' => 'nullable|required_if:status,rejected|string|max:500',
            'settled_on' => 'nullable|required_if:status,settled|date|before_or_equal:today', 'settled_how' => 'nullable|string|max:120'],
            ['settled_paise.*' => 'Enter the amount you agree to pay.', 'decision_note.*' => 'Write the reason for the customer.', 'settled_on.*' => 'Enter the date of payment.']);
        $to = $data['status'];
        DB::transaction(function () use ($claim, $data, $to, $lead) {
            $claim = Claim::lockForUpdate()->findOrFail($claim->id);
            abort_unless(in_array($to, self::NEXT[$claim->status], true), 409, 'This claim is at another step now. Load the page again.');
            abort_if(! auth()->user()->seesAll() && ! ($claim->status === 'new' && $to === 'checking'), 403, 'Only a manager can decide a claim.');
            // "Paid" was pressed by mistake: the decision itself stays as it was.
            $unpaid = $claim->status === 'settled';
            $claim->update(['status' => $to] + match ($unpaid ? 'unpaid' : $to) {
                'unpaid' => ['settled_on' => null, 'settled_how' => null],
                'approved' => ['settled_paise' => (int) $data['settled_paise'], 'decision_note' => $data['decision_note'] ?? null, 'decided_by' => auth()->id(), 'decided_at' => now()],
                'rejected' => ['settled_paise' => 0, 'decision_note' => $data['decision_note'], 'decided_by' => auth()->id(), 'decided_at' => now()],
                'settled' => ['settled_on' => $data['settled_on'], 'settled_how' => $data['settled_how'] ?? null],
                default => ['settled_paise' => 0, 'decision_note' => null, 'decided_by' => null, 'decided_at' => null],
            });
            $lead->log('job', "Claim {$claim->number}: ".($unpaid ? 'not paid yet, ' : '').$to.($to === 'approved' ? ' for '.India::money($claim->settled_paise) : ''));
        });

        return back()->with('success', 'Claim saved.');
    }

    public function photos(Request $request, Claim $claim): RedirectResponse
    {
        $this->allow($claim->lead);
        abort_if($claim->status === 'settled', 409, 'This claim is settled.');
        $data = $request->validate(['photos' => 'required|array|max:10', 'photos.*' => JobPhotos::RULE], ['photos.*' => 'Add up to 10 photos in JPG or PNG format.']);
        foreach ($data['photos'] as $photo) {
            JobPhotos::add($claim->move, $photo, ['claim_id' => $claim->id, 'stage' => 'damage', 'source' => 'staff']);
        }

        return back()->with('success', 'Photos added.');
    }
}
