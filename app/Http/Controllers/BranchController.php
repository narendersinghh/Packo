<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Quotation;
use App\Models\User;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BranchController extends Controller
{
    public function index(): Response
    {
        $company = app(Tenant::class)->company();

        return Inertia::render('Branches', [
            'branches' => Branch::orderBy('name')->get(), 'people' => User::inCompany()->where('active', true)->orderBy('name')->get(['id', 'name', 'branch_id']),
            'company' => ['state_code' => $company->state_code, 'gstin' => $company->gstin, 'invoice_prefix' => $company->setting('invoice_prefix'), 'credit_note_prefix' => $company->setting('credit_note_prefix')],
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $id = $request->integer('id') ?: null;
        $company = app(Tenant::class)->company();
        $prefix = ['nullable', 'regex:/^[A-Z0-9\-]{1,5}$/'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('branches')->where('company_id', $company->id)->ignore($id)], 'address' => 'required|string|max:600', 'state_code' => ['required', Rule::in(array_keys(India::STATES))],
            'gstin' => ['nullable', 'regex:'.India::GSTIN], 'phone' => 'nullable|string|max:20', 'invoice_prefix' => [...$prefix, 'required_with:credit_note_prefix'], 'credit_note_prefix' => [...$prefix, 'required_with:invoice_prefix', 'different:invoice_prefix'], 'active' => 'boolean',
        ], ['gstin.regex' => 'This GSTIN does not look right. It has 15 letters and digits.', '*.regex' => 'Use up to 5 capital letters or digits.', '*.required_with' => 'Give both prefixes, or leave both empty.', 'credit_note_prefix.different' => 'Use another prefix than for invoices.']);
        $bad = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        if (! empty($data['gstin']) && substr($data['gstin'], 0, 2) !== $data['state_code']) {
            $bad('gstin', 'The first two digits of the GSTIN must match the state.');
        }
        // Each GSTIN needs its own unbroken series of invoice numbers.
        if (! empty($data['gstin']) && $data['gstin'] !== $company->gstin && empty($data['invoice_prefix'])) {
            $bad('invoice_prefix', 'A branch with its own GSTIN needs its own invoice and credit note numbers.');
        }
        $used = [...array_map(fn ($k) => $company->setting($k.'_prefix'), ['invoice', 'credit_note']), ...Branch::when($id, fn ($q) => $q->whereKeyNot($id))->get(['invoice_prefix', 'credit_note_prefix'])->flatMap(fn ($b) => [$b->invoice_prefix, $b->credit_note_prefix])->filter()];
        foreach (['invoice_prefix', 'credit_note_prefix'] as $field) {
            if (! empty($data[$field]) && in_array($data[$field], $used, true)) {
                $bad($field, 'This prefix is already used. Choose another, so that numbers never repeat.');
            }
        }
        $id ? Branch::findOrFail($id)->update($data) : Branch::create($data);

        return back()->with('success', 'Branch saved.');
    }

    public function destroy(Branch $branch): RedirectResponse
    {
        abort_if(Invoice::where('branch_id', $branch->id)->exists() || Quotation::where('branch_id', $branch->id)->exists(), 409, 'Quotations or invoices use this branch, so it cannot be deleted. Switch it off instead.');
        DB::transaction(function () use ($branch) {
            User::inCompany()->where('branch_id', $branch->id)->update(['branch_id' => null]);
            Lead::withTrashed()->where('branch_id', $branch->id)->update(['branch_id' => null]);
            Move::where('branch_id', $branch->id)->update(['branch_id' => null]);
            $branch->delete();
        });

        return back()->with('success', 'Branch deleted.');
    }

    private function choice(Request $request): ?int
    {
        return $request->validate(['branch_id' => ['nullable', $this->own('branches')->where('active', true)]])['branch_id'] ?? null;
    }

    public function user(Request $request, User $user): RedirectResponse
    {
        $user->update(['branch_id' => $this->choice($request)]);

        return back()->with('success', "Saved for {$user->name}. New leads they own go to this branch.");
    }

    /** The lead and its open job move together. Quotations and invoices keep the branch they were made with. */
    public function lead(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $id = $this->choice($request);
        DB::transaction(function () use ($lead, $id) {
            $lead->update(['branch_id' => $id]);
            $lead->moves()->whereNotIn('status', ['closed', 'cancelled'])->get()->each->update(['branch_id' => $id]);
            $lead->log('system', $id ? 'Branch set to '.Branch::find($id)->name : 'Branch removed');
        });

        return back();
    }
}
