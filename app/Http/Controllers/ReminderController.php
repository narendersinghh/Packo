<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\ReminderLog;
use App\Models\ReminderRule;
use App\Services\EmailText;
use App\Services\Mailer;
use App\Services\PayLinks;
use App\Services\Reminders;
use App\Services\WhatsApp;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReminderController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Reminders', [
            'rules' => ReminderRule::orderBy('days')->orderBy('channel')->get(), 'hours' => Reminders::hours(), 'variables' => EmailText::LEAD + EmailText::INVOICE,
            'connected' => ['email' => Mailer::connected(), 'whatsapp' => WhatsApp::connected(), 'razorpay' => PayLinks::connected()],
            'log' => $this->page(ReminderLog::with(['invoice:id,number,customer_name', 'email:id,status,error'])->latest('id')->paginate(25), fn ($l) => [
                ...$l->only('id', 'days', 'channel', 'balance_paise', 'created_at', 'lead_id', 'invoice_id'), 'number' => $l->invoice?->number, 'customer' => $l->invoice?->customer_name,
                // For email, what happened after it was handed over counts.
                'status' => $l->status === 'sent' && $l->email ? $l->email->status : $l->status, 'error' => $l->email?->error ?? $l->error]),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $id = $request->integer('id') ?: null;
        $data = $request->validate([
            'channel' => ['required', Rule::in(['whatsapp', 'email'])],
            'days' => ['required', 'integer', 'between:-60,120', Rule::unique('reminder_rules')->where('company_id', app(Tenant::class)->id())->where('channel', $request->input('channel'))->ignore($id)],
            'template' => ['nullable', 'required_if:channel,whatsapp', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'], 'subject' => 'nullable|required_if:channel,email|string|max:200', 'body' => 'nullable|required_if:channel,email|string|max:5000', 'active' => 'boolean',
        ], ['days.unique' => 'There is already a reminder for this day.', 'template.regex' => 'Use the exact template name: small letters, digits and _.', '*.required_if' => 'Fill this in.']);
        foreach ($data['channel'] === 'email' ? ['subject', 'body'] : [] as $field) {
            if ($unknown = EmailText::unknown($data[$field], true)) {
                throw ValidationException::withMessages([$field => 'Packo does not know {'.implode('}, {', $unknown).'}. Choose from the list.']);
            }
        }
        $id ? ReminderRule::findOrFail($id)->update($data) : ReminderRule::create($data);

        return back()->with('success', 'Reminder saved.');
    }

    public function destroy(ReminderRule $rule): RedirectResponse
    {
        $rule->delete();

        return back()->with('success', 'Reminder deleted.');
    }

    public function hours(Request $request): RedirectResponse
    {
        $data = $request->validate(['from' => 'required|date_format:H:i', 'to' => 'required|date_format:H:i|after:from'], ['to.after' => 'The end must be later than the start.']);
        $company = app(Tenant::class)->company();
        $company->update(['settings' => [...($company->settings ?? []), 'reminder_hours' => $data]]);

        return back()->with('success', 'Times saved.');
    }

    /** The off switch for one customer. */
    public function lead(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $off = $request->validate(['off' => 'required|boolean'])['off'];
        $lead->update(['no_reminders' => $off]);
        $lead->log('payment', $off ? 'Payment reminders switched off' : 'Payment reminders switched on');

        return back();
    }
}
