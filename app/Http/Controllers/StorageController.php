<?php

namespace App\Http\Controllers;

use App\Models\Move;
use App\Models\StorageBill;
use App\Models\StorageRelease;
use App\Models\StoredGoods;
use App\Services\StorageBilling;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Goods kept in a warehouse. */
class StorageController extends Controller
{
    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'show' => ['nullable', Rule::in(['active', 'due', 'late', 'ended'])]]);
        // Something to do with money: a draft to issue, or an issued invoice that is not paid.
        $due = fn ($q) => $q->whereHas('bills.invoice', fn ($q) => $q->where('status', 'draft')->orWhere('balance_paise', '>', 0));
        $all = fn () => $this->visible(StoredGoods::query());
        $page = $all()->with(['lead:id,name,phone', 'move:id,number', 'bills:id,stored_goods_id,invoice_id', 'bills.invoice:id,status,balance_paise'])
            ->when($f['show'] ?? 'active', fn ($q, $v) => match ($v) {
                'active' => $q->where('status', 'active'), 'ended' => $q->where('status', 'ended'), 'due' => $due($q), 'late' => $q->where('status', 'active')->where('ends_on', '<', today())
            })
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('location', 'like', $this->like($v))->orWhereHas('lead', fn ($q) => $q->where('name', 'like', $this->like($v)))->orWhereHas('move', fn ($q) => $q->where('number', 'like', $this->like($v)))))
            ->orderBy('status')->orderByRaw('next_bill_on is null')->orderBy('next_bill_on')->orderBy('id')->paginate(25);
        $sum = $all()->where('status', 'active')->toBase()->selectRaw('count(*) as n, coalesce(sum(packages_left), 0) as packages, coalesce(sum(monthly_paise), 0) as monthly')->first();

        return Inertia::render('Warehouse', [
            'filters' => (object) $f, 'summary' => ['count' => (int) $sum->n, 'packages' => (int) $sum->packages, 'monthly' => (int) $sum->monthly, 'due' => $due($all())->count()],
            'rows' => $this->page($page, function ($g) {
                $invoices = $g->bills->pluck('invoice')->filter();

                return [...$g->only('id', 'location', 'packages', 'packages_left', 'status', 'started_on', 'ends_on', 'ended_on', 'monthly_paise', 'next_bill_on', 'lead', 'move'),
                    'drafts' => $invoices->where('status', 'draft')->count(), 'unpaid_paise' => (int) $invoices->where('status', 'issued')->sum(fn ($i) => max(0, $i->balance_paise))];
            }),
        ]);
    }

    private function rules(): array
    {
        return ['location' => 'required|string|max:120', 'ends_on' => 'nullable|date|after_or_equal:started_on|'.self::DAY, 'monthly_paise' => 'required|integer|min:0|max:9999999999', 'notes' => 'nullable|string|max:1000'];
    }

    public function store(Request $request, Move $move): RedirectResponse
    {
        $lead = $this->allow($move->lead);
        abort_if($move->status === 'cancelled', 409, 'This job is cancelled.');
        $data = $request->validate([...$this->rules(), 'packages' => 'required|integer|between:1,99999', 'started_on' => 'required|date|after:-3 years|before:+1 year', 'first_bill_on' => 'required|date|after_or_equal:started_on|before:+2 years'],
            ['first_bill_on.after_or_equal' => 'The first bill cannot be before the goods arrive.']);
        DB::transaction(function () use ($move, $lead, $data) {
            StoredGoods::create([...$data, 'move_id' => $move->id, 'lead_id' => $lead->id, 'packages_left' => $data['packages'], 'next_bill_on' => $data['first_bill_on'], 'created_by' => auth()->id()]);
            $lead->log('job', "{$data['packages']} packages put in storage at {$data['location']}");
        });

        return back()->with('success', 'Storage saved.');
    }

    /** A new monthly charge counts from the next bill. Bills that exist stay as they are. */
    public function update(Request $request, StoredGoods $goods): RedirectResponse
    {
        $this->allow($goods->lead);
        abort_unless($goods->status === 'active', 409, 'These goods have left the storage.');
        $request->merge(['started_on' => $goods->started_on->toDateString()]);
        $goods->update($request->validate($this->rules()));

        return back()->with('success', 'Storage saved.');
    }

    public function release(Request $request, StoredGoods $goods): RedirectResponse
    {
        $lead = $this->allow($goods->lead);
        $data = $request->validate(['packages' => 'required|integer|min:1', 'released_on' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$goods->started_on->toDateString()], 'released_to' => 'required|string|max:120',
            'note' => 'nullable|string|max:300', 'monthly_paise' => 'nullable|integer|min:0|max:9999999999'], ['released_on.after_or_equal' => 'The goods arrived later than this date.', 'released_to.required' => 'Write who took the goods.']);
        DB::transaction(function () use ($goods, $data, $lead) {
            $goods = StoredGoods::lockForUpdate()->findOrFail($goods->id);
            abort_unless($goods->status === 'active', 409, 'These goods have left the storage.');
            if ($data['packages'] > $goods->packages_left) {
                throw ValidationException::withMessages(['packages' => "Only {$goods->packages_left} packages are left."]);
            }
            StorageRelease::create([...collect($data)->except('monthly_paise')->all(), 'stored_goods_id' => $goods->id, 'user_id' => auth()->id()]);
            $left = $goods->packages_left - $data['packages'];
            // Months that started before the goods left still have to be paid, at the price until now.
            StorageBilling::bill($goods->id, Carbon::parse($data['released_on'])->subDay());
            if ($left === 0) {
                $goods->refresh()->update(['packages_left' => 0, 'status' => 'ended', 'ended_on' => $data['released_on'], 'next_bill_on' => null]);
            } else {
                $goods->update(['packages_left' => $left, 'monthly_paise' => $data['monthly_paise'] ?? $goods->monthly_paise]);
            }
            $lead->log('job', "{$data['packages']} packages left storage, taken by {$data['released_to']}. {$left} left.");
        });

        return back()->with('success', 'Release saved.');
    }

    /** Someone deleted the draft of a month by mistake. */
    public function again(StorageBill $bill): RedirectResponse
    {
        $goods = $bill->goods;
        $this->allow($goods->lead);
        $invoice = DB::transaction(function () use ($bill, $goods) {
            $bill = StorageBill::lockForUpdate()->findOrFail($bill->id);
            abort_if($bill->invoice_id, 409, 'This month already has an invoice.');

            return StorageBilling::draft($bill, $goods);
        });

        return redirect("/invoices/{$invoice->id}")->with('success', 'Draft made again. Choose the tax rule, then issue it.');
    }
}
