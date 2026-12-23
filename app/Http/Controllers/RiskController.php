<?php

namespace App\Http\Controllers;

use App\Models\Move;
use App\Models\RiskCover;
use App\Services\Moving;
use App\Services\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Declared value and the charge for risk. The company's own risk charge (FOV) is never mixed up with a real insurance policy. */
class RiskController extends Controller
{
    private const POLICY = ['insurer' => 'nullable|string|max:120', 'policy_number' => 'nullable|string|max:60', 'policy_date' => 'nullable|date|'.self::DAY];

    /** The percentage always comes from the settings, not from the form. */
    private function data(Request $request): array
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['fov', 'insurance'])], 'items' => 'required|array|min:1|max:200', 'items.*.name' => 'required|string|max:160', 'items.*.qty' => 'required|integer|between:1,999',
            'items.*.paise' => 'required|integer|min:1|max:99999999999', 'insurer' => 'nullable|required_if:kind,insurance|string|max:120'],
            ['items.*' => 'Add at least one item.', 'items.*.name.*' => 'Write the name of each item.', 'items.*.paise.*' => 'Enter the value of each item.', 'items.*.qty.*' => 'Check the quantities.', 'insurer.*' => 'Write the name of the insurance company.']);
        $settings = Moving::settings();
        $percent = (float) $settings[$data['kind'].'_percent'];
        abort_unless($percent > 0, 409, 'An admin has to enter the percentage in Settings, Risk, claims and reviews first.');
        $items = array_map(fn ($i) => ['name' => $i['name'], 'qty' => (int) $i['qty'], 'paise' => (int) $i['paise']], array_values($data['items']));
        $declared = array_sum(array_column($items, 'paise'));

        return ['kind' => $data['kind'], 'items' => $items, 'declared_paise' => $declared, 'percent' => $percent, 'charge_paise' => (int) round($declared * $percent / 100), 'terms' => $settings['risk_terms'] ?: null,
            ...($data['kind'] === 'insurance' ? ['insurer' => $data['insurer']] : ['insurer' => null, 'policy_number' => null, 'policy_date' => null])];
    }

    public function store(Request $request, Move $move): RedirectResponse
    {
        $lead = $this->allow($move->lead);
        $data = $this->data($request);
        DB::transaction(function () use ($move, $lead, $data) {
            Move::lockForUpdate()->findOrFail($move->id);
            foreach (RiskCover::where('move_id', $move->id)->where('status', '!=', 'replaced')->get() as $old) {
                abort_if($old->status === 'waiting', 409, 'There is already a declaration waiting for the customer.');
                abort_if($old->status === 'accepted' && ! auth()->user()->seesAll(), 403, 'Only a manager can replace a declaration that the customer accepted.');
                $old->update(['status' => 'replaced']);
            }
            $cover = RiskCover::create([...$data, 'move_id' => $move->id, 'lead_id' => $lead->id, 'created_by' => auth()->id()]);
            $lead->log('job', $cover->kindName()." declaration made for {$move->number}");
        });

        return back()->with('success', 'Declaration saved. The customer can accept it on the tracking link or on paper.');
    }

    public function update(Request $request, RiskCover $cover): RedirectResponse
    {
        $this->allow($cover->lead);
        $data = $this->data($request);
        DB::transaction(function () use ($cover, $data) {
            $cover = RiskCover::lockForUpdate()->findOrFail($cover->id);
            abort_unless($cover->status === 'waiting', 409, 'The customer has already answered. Make a new declaration.');
            $cover->update($data);
        });

        return back()->with('success', 'Declaration saved.');
    }

    /** The customer signed on paper, or said no. */
    public function answer(Request $request, RiskCover $cover): RedirectResponse
    {
        $lead = $this->allow($cover->lead);
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'declined'])], 'name' => 'required|string|min:2|max:100', 'on' => 'required|date|before_or_equal:today|'.self::DAY]);
        DB::transaction(function () use ($cover, $data, $lead) {
            $cover = RiskCover::lockForUpdate()->findOrFail($cover->id);
            abort_unless($cover->status === 'waiting', 409, 'The customer has already answered.');
            $cover->update(['status' => $data['status'], 'decided_by' => $data['name'], 'decided_at' => $data['on'], 'decided_how' => 'paper']);
            $lead->log('job', $cover->kindName()." {$data['status']} on paper by {$data['name']}");
        });

        return back()->with('success', 'Saved.');
    }

    /** The insurer gives the policy number later, often after the customer accepted. */
    public function policy(Request $request, RiskCover $cover): RedirectResponse
    {
        $this->allow($cover->lead);
        abort_unless($cover->kind === 'insurance' && $cover->status === 'accepted', 409, 'Only an accepted insurance declaration has a policy.');
        $cover->update($request->validate([...self::POLICY, 'insurer' => 'required|string|max:120', 'policy_number' => 'required|string|max:60']));

        return back()->with('success', 'Policy saved.');
    }

    public static function render(RiskCover $cover): Response
    {
        return Pdf::response('pdf.risk', ['cover' => $cover->load('move.lead'), 'title' => ($cover->kind === 'fov' ? 'Carrier risk declaration ' : 'Insurance declaration ').$cover->move->number,
            'watermark' => ['waiting' => 'NOT ACCEPTED YET', 'declined' => 'DECLINED', 'replaced' => 'REPLACED'][$cover->status] ?? null]);
    }

    public function pdf(RiskCover $cover): Response
    {
        $this->allow($cover->lead);

        return self::render($cover);
    }
}
