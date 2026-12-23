<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LibraryItem;
use App\Models\Survey;
use App\Models\SurveyItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SurveyController extends Controller
{
    private function rules(?Survey $survey = null): array
    {
        // Someone who left stays on the surveys they did, but cannot be given new ones.
        $kept = $survey?->surveyor_id && request()->integer('surveyor_id') === $survey->surveyor_id;

        return ['mode' => ['required', Rule::in(['visit', 'video', 'photos'])], 'scheduled_at' => 'nullable|date|'.self::MOMENT,
            'surveyor_id' => ['nullable', $kept ? $this->own('users') : $this->own('users')->where('active', true)], 'notes' => 'nullable|string|max:5000'];
    }

    public function store(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $survey = Survey::create([...$request->validate($this->rules()), 'lead_id' => $lead->id]);
        $lead->log('survey', 'Survey planned'.($survey->scheduled_at ? ' for '.$survey->scheduled_at->format('d M, g:i A') : ''));

        return redirect("/surveys/{$survey->id}");
    }

    /** The person who visits the home may fill in the survey, also when the lead belongs to a colleague. */
    private function visit(Survey $survey): Lead
    {
        return $survey->lead && $survey->surveyor_id === auth()->id() ? $survey->lead : $this->allow($survey->lead);
    }

    public function show(Survey $survey): Response
    {
        $lead = $this->visit($survey);
        $user = auth()->user();

        return Inertia::render('Survey', [
            'survey' => $survey->load('items')->withoutRelations()->toArray() + ['items' => $survey->items, 'lead' => $lead->only('id', 'name', 'phone') + ['from' => $lead->address('pickup'), 'open' => $user->seesAll() || $lead->owner_id === $user->id]],
            'library' => LibraryItem::orderBy('room')->orderBy('name')->get(['id', 'room', 'name', 'cft']),
        ]);
    }

    public function update(Request $request, Survey $survey): RedirectResponse
    {
        $lead = $this->visit($survey);
        $data = $request->validate([...$this->rules($survey), 'status' => ['required', Rule::in(['scheduled', 'done', 'cancelled'])],
            'items' => 'array|max:400', 'items.*.room' => 'required|string|max:40', 'items.*.name' => 'required|string|max:80',
            'items.*.qty' => 'required|integer|between:1,999', 'items.*.cft' => 'required|numeric|between:0,9999', 'items.*.fragile' => 'boolean',
            'items.*.dismantle' => 'boolean', 'items.*.declared_value_paise' => 'integer|min:0|max:99999999999', 'items.*.remarks' => 'nullable|string|max:200']);
        DB::transaction(function () use ($survey, $data, $lead) {
            $items = $data['items'] ?? [];
            unset($data['items']);
            $finished = $data['status'] === 'done' && $survey->status !== 'done';
            $survey->items()->delete();
            foreach ($items as $item) {
                SurveyItem::create([...collect($item)->only(['room', 'name', 'qty', 'cft', 'fragile', 'dismantle', 'declared_value_paise', 'remarks'])->all(), 'survey_id' => $survey->id]);
            }
            $survey->update([...$data, 'total_cft' => array_sum(array_map(fn ($i) => $i['qty'] * $i['cft'], $items))]);
            if ($finished) {
                $lead->log('survey', "Survey done: {$survey->total_cft} CFT, ".array_sum(array_column($items, 'qty')).' items');
            }
        });

        return back()->with('success', 'Survey saved.');
    }

    public function destroy(Survey $survey): RedirectResponse
    {
        $lead = $this->allow($survey->lead);
        $survey->delete();

        return redirect("/leads/{$lead->id}");
    }
}
