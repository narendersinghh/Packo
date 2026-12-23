<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\Lead;
use App\Models\LibraryItem;
use App\Models\LostReason;
use App\Models\Source;
use App\Models\Stage;
use App\Models\TaxRule;
use App\Support\India;
use App\Support\Lookups;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SettingsController extends Controller
{
    private const LISTS = ['stages' => Stage::class, 'sources' => Source::class, 'reasons' => LostReason::class, 'fields' => CustomField::class, 'items' => LibraryItem::class, 'taxes' => TaxRule::class];

    public function show(Request $request): Response
    {
        $company = app(Tenant::class)->company();

        return Inertia::render('Settings', [
            'tab' => $request->string('tab')->value() ?: 'company',
            'details' => [...$company->only('name', 'legal_name', 'phone', 'email', 'website', 'address', 'state_code', 'gstin', 'pan'), 'bank' => $company->bank_details ?? (object) [], 'has_logo' => (bool) $company->logo_path],
            'settings' => $company->allSettings(),
            'fields' => CustomField::orderBy('position')->get(), 'items' => LibraryItem::orderBy('room')->orderBy('name')->get(), 'taxes' => TaxRule::orderBy('name')->get(),
        ]);
    }

    public function company(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:120', 'legal_name' => 'nullable|string|max:160', 'phone' => 'nullable|string|max:20', 'email' => 'nullable|email|max:255', 'website' => 'nullable|string|max:255', 'address' => 'nullable|string|max:600',
            'state_code' => ['nullable', Rule::in(array_keys(India::STATES))], 'gstin' => ['nullable', 'regex:'.India::GSTIN], 'pan' => ['nullable', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
            'bank' => 'array', 'bank.*' => 'nullable|string|max:120', 'logo' => 'nullable|file|max:4096|mimetypes:image/jpeg,image/png,image/webp',
        ], ['gstin.regex' => 'This GSTIN does not look right. It has 15 letters and digits.', 'pan.regex' => 'This PAN does not look right.']);
        $company = app(Tenant::class)->company();
        if (! empty($data['gstin']) && ! empty($data['state_code']) && substr($data['gstin'], 0, 2) !== $data['state_code']) {
            return back()->withErrors(['gstin' => 'The first two digits of the GSTIN must match the state.']);
        }
        if ($request->hasFile('logo')) {
            $path = "companies/{$company->id}/logo-".time().'.jpg';
            Storage::disk('local')->put($path, AttachmentController::cleanImage($request->file('logo'), 600));
            if ($company->logo_path) {
                Storage::disk('local')->delete($company->logo_path);
            }
            $data['logo_path'] = $path;
        }
        $data['bank_details'] = collect($data['bank'] ?? [])->only('holder', 'account', 'ifsc', 'bank', 'upi')->filter()->all();
        unset($data['bank'], $data['logo']);
        $company->update($data);

        return back()->with('success', 'Company details saved.');
    }

    public function options(Request $request): RedirectResponse
    {
        $prefix = ['sometimes', 'required', 'regex:/^[A-Z0-9\-]{1,5}$/'];
        $data = $request->validate([
            'auto_assign' => 'sometimes|boolean', 'invoice_prefix' => $prefix, 'credit_note_prefix' => $prefix, 'quotation_prefix' => $prefix, 'receipt_prefix' => $prefix, 'lr_prefix' => $prefix, 'job_prefix' => $prefix,
            'quotation_valid_days' => 'sometimes|required|integer|between:1,180', 'invoice_due_days' => 'sometimes|required|integer|between:0,180', 'quotation_terms' => 'sometimes|nullable|string|max:8000',
            'invoice_terms' => 'sometimes|nullable|string|max:8000', 'lr_terms' => 'sometimes|nullable|string|max:8000', 'task_types' => 'sometimes|required|array|min:1|max:20', 'task_types.*' => 'required|string|max:40',
            'rates' => 'sometimes|array', 'rates.*' => 'required|numeric|between:0,9999999',
        ], ['*.regex' => 'Use up to 5 capital letters or digits.']);
        $company = app(Tenant::class)->company();
        $company->update(['settings' => [...($company->settings ?? []), ...$data]]);

        return back()->with('success', 'Settings saved.');
    }

    public function saveItem(Request $request, string $list): RedirectResponse
    {
        $class = self::LISTS[$list] ?? abort(404);
        $id = $request->integer('id') ?: null;
        $company = app(Tenant::class)->id();
        $unique = fn (string $table) => Rule::unique($table, 'name')->where('company_id', $company)->ignore($id);
        $data = $request->validate(match ($list) {
            'stages' => ['name' => 'required|string|max:60', 'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'kind' => ['required', Rule::in(['open', 'booked', 'won', 'lost'])], 'is_initial' => 'boolean'],
            'sources' => ['name' => ['required', 'string', 'max:60', $unique('sources')]], 'reasons' => ['name' => ['required', 'string', 'max:80', $unique('lost_reasons')]],
            'fields' => ['label' => 'required|string|max:60', 'type' => ['required', Rule::in(CustomField::TYPES)], 'options' => 'nullable|required_if:type,dropdown|array|max:40', 'options.*' => 'string|max:60', 'required' => 'boolean', 'active' => 'boolean'],
            'items' => ['room' => 'required|string|max:40', 'name' => 'required|string|max:80', 'cft' => 'required|numeric|between:0,9999'],
            'taxes' => ['name' => 'required|string|max:100', 'sac' => 'nullable|digits_between:4,8', 'rate' => 'required|numeric|between:0,40', 'mode' => ['required', Rule::in(['forward', 'reverse', 'exempt'])], 'note' => 'nullable|string|max:300',
                'effective_from' => 'required|date', 'effective_to' => 'nullable|date|after_or_equal:effective_from', 'confirmed' => 'boolean'],
        });
        $record = $id ? $class::findOrFail($id) : new $class;

        DB::transaction(function () use ($record, $data, $list, $id) {
            if ($list === 'stages') {
                $first = ! empty($data['is_initial']);
                abort_if($first && $data['kind'] !== 'open', 409, 'The first stage must be an open stage.');
                abort_if($id && $record->is_initial && ! $first, 409, 'Choose another first stage instead of clearing this one.');
                abort_if($id && $record->kind !== $data['kind'] && (Lead::where('stage_id', $id)->exists() || $this->onlyOfKind($record)), 409, 'This stage is in use or is the only one of its kind, so its meaning cannot change.');
                if ($first) {
                    Stage::where('is_initial', true)->whereKeyNot($id)->get()->each->update(['is_initial' => false]);
                }
                if (! $id) {
                    $data['position'] = Stage::max('position') + 1;
                }
            }
            if ($list === 'fields' && ! $id) {
                $data['position'] = CustomField::max('position') + 1;
            }
            // Changing a rate needs a fresh check by the accountant.
            if ($list === 'taxes' && $id && (array_diff_assoc(collect($data)->only('rate', 'mode', 'sac')->map(fn ($v) => (string) $v)->all(), collect($record->only('rate', 'mode', 'sac'))->map(fn ($v) => (string) $v)->all()))) {
                $data['confirmed'] = false;
            }
            $record->fill($data)->save();
        });

        return back()->with('success', 'Saved.');
    }

    private function onlyOfKind(Stage $stage): bool
    {
        return $stage->kind !== 'open' && Stage::where('kind', $stage->kind)->count() === 1;
    }

    public function orderStages(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => 'required|array', 'ids.*' => 'integer'])['ids'];
        foreach (Stage::whereIn('id', $ids)->get() as $stage) {
            $stage->updateQuietly(['position' => array_search($stage->id, $ids)]);
        }
        Lookups::forget(app(Tenant::class)->id());

        return back();
    }

    public function deleteStage(Request $request, Stage $stage): RedirectResponse
    {
        abort_if($stage->is_initial || $this->onlyOfKind($stage), 409, 'This stage is needed. Choose another first, booked, won or lost stage before deleting it.');
        $to = $request->validate(['move_to' => ['nullable', $this->own('stages'), Rule::notIn([$stage->id])]])['move_to'] ?? null;
        DB::transaction(function () use ($stage, $to) {
            $leads = Lead::withTrashed()->where('stage_id', $stage->id)->with('stage')->get();
            if ($leads->isNotEmpty()) {
                abort_unless($to, 409, 'Choose where the leads in this stage should go.');
                $target = Stage::findOrFail($to);
                abort_if($target->kind !== $stage->kind, 409, 'Move the leads to a stage with the same meaning.');
                Lead::withTrashed()->where('stage_id', $stage->id)->update(['stage_id' => $target->id]);
            }
            $stage->delete();
        });

        return back()->with('success', 'Stage deleted.');
    }

    public function deleteItem(string $list, int $id): RedirectResponse
    {
        abort_if($list === 'stages', 404);
        $record = (self::LISTS[$list] ?? abort(404))::findOrFail($id);
        abort_if($list === 'sources' && Lead::withTrashed()->where('source_id', $id)->exists(), 409, 'Leads use this source, so it cannot be deleted. You can rename it.');
        abort_if($list === 'reasons' && Lead::withTrashed()->where('lost_reason_id', $id)->exists(), 409, 'Leads use this reason, so it cannot be deleted. You can rename it.');
        abort_if($list === 'taxes' && DB::table('document_lines')->where('tax_rule_id', $id)->exists(), 409, 'Documents use this tax rule. Give it an end date instead.');
        $record->delete();

        return back()->with('success', 'Deleted.');
    }

    public function logo(): StreamedResponse
    {
        $path = app(Tenant::class)->company()->logo_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, 'logo.jpg', ['Content-Type' => 'image/jpeg']);
    }

    public function audit(Request $request): Response
    {
        $f = $request->validate(['user' => 'nullable|integer', 'q' => 'nullable|string|max:60']);
        $page = AuditLog::with('user:id,name')->when($f['user'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('action', 'like', $this->like($v))->orWhere('summary', 'like', $this->like($v))->orWhere('subject_type', 'like', $this->like($v))))
            ->latest('id')->paginate(50);

        return Inertia::render('Audit', ['filters' => (object) $f, 'entries' => $this->page($page, fn ($a) => $a->toArray())]);
    }
}
