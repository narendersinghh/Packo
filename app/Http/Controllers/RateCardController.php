<?php

namespace App\Http\Controllers;

use App\Models\RateCard;
use App\Services\QuoteCalculator;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RateCardController extends Controller
{
    public function index(): Response
    {
        $old = app(Tenant::class)->company()->setting('rates');

        return Inertia::render('RateCards', [
            'cards' => RateCard::orderByDesc('is_default')->orderBy('name')->get(), 'labels' => QuoteCalculator::RATES,
            // Rates typed in Settings before there were cards are offered as the start of the first one.
            'start' => (object) (RateCard::exists() ? [] : array_filter(array_intersect_key($old, QuoteCalculator::RATES))),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $id = $request->integer('id') ?: null;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('rate_cards')->where('company_id', app(Tenant::class)->id())->ignore($id)], 'is_default' => 'boolean', 'active' => 'boolean',
            'rates' => 'present|array:'.implode(',', array_keys(QuoteCalculator::RATES)), 'rates.*' => 'nullable|numeric|between:0,9999999', 'rates.insurance_percent' => 'nullable|numeric|between:0,100',
            'vehicles' => 'present|array|max:50', 'vehicles.*.name' => 'required|string|max:60', 'vehicles.*.cft' => 'nullable|numeric|between:0,99999',
            'vehicles.*.charge' => 'required|numeric|between:0,9999999', 'vehicles.*.included_km' => 'nullable|numeric|between:0,9999', 'vehicles.*.per_km' => 'nullable|numeric|between:0,99999',
        ], ['vehicles.*.name.required' => 'Every vehicle needs a name.', 'vehicles.*.charge.required' => 'Every vehicle needs a charge.'],
            collect(QuoteCalculator::RATES)->mapWithKeys(fn ($label, $key) => ["rates.{$key}" => "\"{$label}\""])->all());
        $data['rates'] = array_map('floatval', array_filter($data['rates']));
        $data['vehicles'] = array_map(fn ($v) => ['name' => $v['name'], ...array_map(fn ($k) => (float) ($v[$k] ?? 0), array_combine($keys = ['cft', 'charge', 'included_km', 'per_km'], $keys))], array_values($data['vehicles']));
        DB::transaction(function () use ($id, $data) {
            $card = $id ? RateCard::findOrFail($id) : new RateCard;
            $card->fill($data);
            $card->is_default = $card->active !== false && (($data['is_default'] ?? false) || RateCard::where(['is_default' => true, 'active' => true])->when($id, fn ($q) => $q->whereKeyNot($id))->doesntExist());
            $card->save();
            if ($card->is_default) {
                RateCard::whereKeyNot($card->id)->where('is_default', true)->get()->each->update(['is_default' => false]);
            }
        });

        return back()->with('success', 'Rate card saved.');
    }

    public function destroy(RateCard $card): RedirectResponse
    {
        $card->delete();

        return back()->with('success', 'Rate card deleted. Quotations made with it stay as they are.');
    }
}
