<?php

namespace App\Http\Controllers;

use App\Models\Move;
use App\Models\Payment;
use App\Models\TripAdvance;
use App\Models\TripExpense;
use App\Models\TripSettlement;
use App\Services\PrivateFiles;
use App\Services\TripMoney;
use App\Support\India;
use App\Support\Once;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Trip expenses with their approval, driver advances and settlement. */
class TripController extends Controller
{
    /** All expenses of the company, for managers. */
    public function index(Request $request): Response
    {
        $f = $request->validate(['status' => 'nullable|in:pending,approved,rejected,cancelled', 'kind' => ['nullable', Rule::in(array_keys(TripExpense::KINDS))], 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $query = fn () => TripExpense::query()->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('spent_on', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('spent_on', '<=', $v));

        return Inertia::render('Operations/Expenses', [
            'filters' => (object) $f, 'kinds' => TripExpense::KINDS, 'limit' => TripMoney::limit(), 'waiting' => TripExpense::where('status', 'pending')->count(),
            'expenses' => $this->page($query()->with(['move:id,number', 'worker:id,name', 'vendor:id,name', 'recorder:id,name'])->orderByRaw("status = 'pending' desc")->latest('spent_on')->latest('id')->paginate(30), fn ($e) => $e->toArray()),
            'totals' => $query()->where('status', 'approved')->toBase()->selectRaw('kind, sum(amount_paise) as amount')->groupBy('kind')->pluck('amount', 'kind')->map(fn ($v) => (int) $v),
        ]);
    }

    public function limit(Request $request): RedirectResponse
    {
        FleetController::setting('expense_limit_paise', (int) $request->validate(['limit_paise' => 'required|integer|min:0|max:9999999999'])['limit_paise']);

        return back()->with('success', 'Approval amount saved. It counts for expenses added from now on.');
    }

    public function store(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $manage = $request->user()->seesAll();
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys($manage ? TripExpense::KINDS : array_diff_key(TripExpense::KINDS, ['vendor' => 1])))], 'amount_paise' => 'required|integer|min:100|max:99999999999', 'mode' => ['required', Rule::in(Payment::MODES)],
            'worker_id' => ['nullable', $this->own('workers')], 'vendor_id' => [Rule::requiredIf($request->input('kind') === 'vendor'), 'nullable', $this->own('vendors')], 'spent_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'notes' => 'nullable|string|max:300|required_if:kind,other', 'file' => 'nullable|'.PrivateFiles::RULE, 'request_key' => Once::RULE,
        ], ['notes.required_if' => 'Write what it was for.', 'vendor_id.required' => 'Choose the vendor.', 'file.mimetypes' => 'Use a photo or a PDF.', 'amount_paise.min' => 'Fill in the amount.']);
        unset($data['file']);
        if ($data['kind'] !== 'vendor') {
            $data['vendor_id'] = null;
        }
        if (! empty($data['request_key']) && ($old = TripExpense::where('request_key', $data['request_key'])->first())) {
            return back()->with('success', $old->status === 'pending' ? 'Saved. A manager has to approve it.' : 'Expense saved.');
        }
        $file = $request->hasFile('file') ? PrivateFiles::keep($request->file('file'), "jobs/{$move->id}/bills") : [];
        $expense = Once::run(fn () => TripMoney::spend($move, [...$data, ...$file], $request->user()));
        if (! $expense) {
            PrivateFiles::forget($file['path'] ?? null);
        }

        return back()->with('success', $expense?->status === 'pending' ? 'Saved. It is above '.India::money(TripMoney::limit()).', so a manager has to approve it.' : 'Expense saved.');
    }

    private function mayOpen(TripExpense $expense): void
    {
        $this->allow($expense->move->lead);
        abort_if($expense->kind === 'vendor' && ! auth()->user()->seesAll(), 403);
    }

    public function bill(TripExpense $expense): StreamedResponse
    {
        $this->mayOpen($expense);

        return PrivateFiles::send($expense->path, $expense->file_name ?? 'bill', $expense->mime);
    }

    public function decide(Request $request, TripExpense $expense): RedirectResponse
    {
        $data = $request->validate(['approve' => 'required|boolean', 'note' => 'nullable|string|max:200|required_if:approve,false,0'], ['note.required_if' => 'Write why it is refused.']);
        TripMoney::decide($expense, $data['approve'], $data['note'] ?? null, $request->user());

        return back()->with('success', $data['approve'] ? 'Expense approved.' : 'Expense refused.');
    }

    public function cancel(Request $request, TripExpense $expense): RedirectResponse
    {
        $this->mayOpen($expense);
        TripMoney::cancel($expense, $request->user());

        return back()->with('success', 'Expense cancelled.');
    }

    public function advance(Request $request, Move $move): RedirectResponse
    {
        $data = $request->validate(['worker_id' => ['required', $this->own('workers')], 'amount_paise' => 'required|integer|min:100|max:99999999999', 'mode' => ['required', Rule::in(Payment::MODES)],
            'given_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'notes' => 'nullable|string|max:300', 'request_key' => Once::RULE], ['worker_id.required' => 'Choose who took the money.', 'amount_paise.min' => 'Fill in the amount.']);
        Once::run(fn () => TripMoney::advance($move, $data, $request->user()));

        return back()->with('success', 'Advance saved.');
    }

    public function cancelAdvance(Request $request, TripAdvance $advance): RedirectResponse
    {
        TripMoney::cancelAdvance($advance, $request->user());

        return back()->with('success', 'Advance cancelled.');
    }

    public function settle(Request $request, Move $move): RedirectResponse
    {
        $data = $request->validate(['worker_id' => ['required', $this->own('workers')], 'balance_paise' => 'required|integer', 'mode' => ['required', Rule::in(Payment::MODES)], 'settled_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'notes' => 'nullable|string|max:300']);
        TripMoney::settle($move, $data, $request->user());

        return back()->with('success', 'Trip settled.');
    }

    public function undo(TripSettlement $settlement): RedirectResponse
    {
        DB::transaction(fn () => TripMoney::undo($settlement));

        return back()->with('success', 'The settlement is open again.');
    }
}
