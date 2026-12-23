<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\MaterialEntry;
use App\Models\MaterialItem;
use App\Models\Move;
use App\Models\Vendor;
use App\Services\Stock;
use App\Support\Once;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MaterialController extends Controller
{
    /** What movers usually keep. Added only when someone asks for it. */
    private const USUAL = ['Carton, small' => 'pieces', 'Carton, medium' => 'pieces', 'Carton, large' => 'pieces', 'Wardrobe box' => 'pieces', 'Bubble wrap' => 'metres', 'Corrugated roll' => 'metres', 'Stretch film' => 'rolls', 'Tape' => 'rolls', 'Foam sheet' => 'metres', 'Gunny bag' => 'pieces', 'Rope' => 'metres'];

    private static function row(MaterialItem $m): array
    {
        return $m->only('id', 'name', 'unit', 'low_stock', 'stock_qty', 'stock_value_paise', 'active') + ['low' => $m->isLow() && $m->low_stock > 0];
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:60', 'show' => 'nullable|in:low,off']);
        $show = $f['show'] ?? null;
        $low = fn ($q) => $q->where('active', true)->where('low_stock', '>', 0)->whereColumn('stock_qty', '<=', 'low_stock');
        $page = MaterialItem::where('active', $show !== 'off')->when($show === 'low', $low)->when($f['q'] ?? null, fn ($q, $v) => $q->where('name', 'like', $this->like($v)))->orderBy('name')->paginate(50);

        return Inertia::render('Operations/Materials', ['filters' => (object) $f, 'items' => $this->page($page, self::row(...)), 'low' => MaterialItem::where($low)->count(), 'value' => (int) MaterialItem::sum('stock_value_paise'),
            'empty' => MaterialItem::doesntExist(), 'vendors' => Vendor::where('active', true)->orderBy('name')->get(['id', 'name'])]);
    }

    public function show(MaterialItem $item): Response
    {
        return Inertia::render('Operations/Material', ['item' => self::row($item), 'vendors' => Vendor::where('active', true)->orderBy('name')->get(['id', 'name']),
            'entries' => $this->page(MaterialEntry::where('material_item_id', $item->id)->with(['move:id,number', 'vendor:id,name', 'user:id,name'])->latest('id')->paginate(30), fn ($e) => $e->makeHidden('request_key')->toArray())]);
    }

    private function data(Request $request, ?MaterialItem $item = null): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('material_items')->where('company_id', app(Tenant::class)->id())->ignore($item?->id)], 'unit' => 'required|string|max:20',
            'low_stock' => 'required|numeric|between:0,999999', 'active' => 'boolean'], ['name.unique' => 'This item is already in the list. It may be switched off.']);
    }

    public function store(Request $request): RedirectResponse
    {
        $item = MaterialItem::create($this->data($request));

        return back()->with('success', "{$item->name} added. Record a purchase to put stock in.");
    }

    public function update(Request $request, MaterialItem $item): RedirectResponse
    {
        $item->update($this->data($request, $item));

        return back()->with('success', "{$item->name} saved.");
    }

    public function usual(): RedirectResponse
    {
        foreach (self::USUAL as $name => $unit) {
            MaterialItem::firstOrCreate(['name' => $name], ['unit' => $unit]);
        }

        return back()->with('success', 'Items added. Record a purchase or a count to put stock in.');
    }

    public function buy(Request $request, MaterialItem $item): RedirectResponse
    {
        $data = $request->validate(['qty' => 'required|numeric|between:0.01,999999', 'cost_paise' => 'required|integer|min:0|max:99999999999', 'vendor_id' => ['nullable', $this->own('vendors')], 'owed' => 'boolean', 'bill_number' => 'nullable|string|max:40',
            'entry_date' => 'required|date_format:Y-m-d|before_or_equal:today', 'notes' => 'nullable|string|max:300', 'request_key' => Once::RULE]);
        if (! empty($data['owed']) && empty($data['vendor_id'])) {
            return back()->withErrors(['vendor_id' => 'Choose the vendor who will be paid.']);
        }
        Once::run(fn () => Stock::buy($item, $data, $request->user()));

        return back()->with('success', 'Purchase saved.');
    }

    public function count(Request $request, MaterialItem $item): RedirectResponse
    {
        $data = $request->validate(['qty' => 'required|numeric|between:0,999999', 'notes' => 'required|string|max:300'], ['notes.required' => 'Write why it changed, such as "monthly count" or "damaged by water".']);
        Stock::count($item, (float) $data['qty'], $data['notes']);
        AuditLog::record('counted', $item, null, "{$item->name}: {$data['qty']} {$item->unit}, {$data['notes']}");

        return back()->with('success', 'Stock corrected.');
    }

    public function cancel(Request $request, MaterialEntry $entry): RedirectResponse
    {
        Stock::cancelPurchase($entry, $request->validate(['reason' => 'required|string|max:200'])['reason'], $request->user());

        return back()->with('success', 'Purchase cancelled.');
    }

    /** Taken for a job, or brought back from it. */
    public function forJob(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        abort_if($move->status === 'cancelled' && $request->input('kind') === 'issue', 409, 'This job is cancelled.');
        $data = $request->validate(['kind' => 'required|in:issue,return', 'lines' => 'required|array|min:1|max:50', 'lines.*.item_id' => ['required', 'integer', 'distinct', $this->own('material_items')], 'lines.*.qty' => 'required|numeric|between:0.01,999999',
            'entry_date' => 'required|date_format:Y-m-d|before_or_equal:today', 'request_key' => Once::RULE], ['lines.required' => 'Fill in a quantity first.']);
        if (empty($data['request_key']) || MaterialEntry::where('request_key', $data['request_key'].':0')->doesntExist()) {
            Once::run(fn () => Stock::forJob($move, $data['kind'], $data['lines'], $data['entry_date'], $data['request_key'] ?? null));
            AuditLog::record($data['kind'] === 'issue' ? 'took material for' : 'brought material back from', $move, null, $move->number.': '.count($data['lines']).' item(s)');
        }

        return back()->with('success', $data['kind'] === 'issue' ? 'Material taken for this job.' : 'Material is back in the store.');
    }
}
