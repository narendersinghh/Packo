<?php

namespace App\Http\Controllers;

use App\Connections\WebsiteForm;
use App\Models\Connection;
use App\Models\CustomField;
use App\Models\WebForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Making and changing the enquiry forms for the website. */
class WebFormController extends Controller
{
    private function choices(): array
    {
        return WebForm::FIELDS + CustomField::where('active', true)->orderBy('position')->get(['id', 'label'])->mapWithKeys(fn ($f) => ["custom_{$f->id}" => $f->label])->all();
    }

    public function index(): Response
    {
        $c = Connection::for('website-form');

        return Inertia::render('Captured/Forms', ['forms' => WebForm::orderBy('id')->get()->map(fn ($f) => [...$f->toArray(), 'url' => url("/f/{$f->token}")]), 'starter' => WebForm::starter(), 'choices' => $this->choices(),
            'script' => url('/form.js'), 'connected' => (bool) $c, 'sites' => $c ? array_values(array_filter(WebsiteForm::sites($c), fn ($s) => ! str_contains($s, '//www.'))) : []]);
    }

    public function save(Request $request, ?WebForm $form = null): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'active' => 'required|boolean', 'title' => 'required|string|max:120', 'intro' => 'nullable|string|max:500', 'button' => 'required|string|max:40', 'thanks' => 'required|string|max:500',
            'consent' => 'nullable|string|max:300', 'fields' => 'required|array|max:30', 'fields.*.key' => ['required', 'distinct', Rule::in(array_keys($this->choices()))], 'fields.*.label' => 'required|string|max:120', 'fields.*.required' => 'required|boolean'],
            ['fields.*.label.required' => 'Every question needs some text.']);
        $keys = array_column($data['fields'], 'key');
        if (array_diff(['name', 'phone'], $keys)) {
            return back()->withErrors(['fields' => 'A form always asks for the name and the phone number.']);
        }
        // Without a phone number there is no lead.
        $data['fields'] = array_map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'required' => $f['required'] || in_array($f['key'], ['name', 'phone'], true)], array_values($data['fields']));
        $form?->exists ? $form->update($data) : WebForm::create($data);

        return back()->with('success', 'Form saved.');
    }

    public function destroy(WebForm $form): RedirectResponse
    {
        $form->delete();

        return back()->with('success', 'Form deleted. Take its code out of your website too.');
    }
}
