<?php

namespace App\Http\Controllers;

use App\Models\Email;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Quotation;
use App\Services\EmailText;
use App\Services\Mailer;
use App\Services\Pdf;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmailController extends Controller
{
    public function templates(): Response
    {
        EmailText::starters();

        return Inertia::render('EmailTemplates', ['templates' => EmailTemplate::orderBy('name')->get(['id', 'name', 'subject', 'body']), 'variables' => EmailText::LEAD, 'connected' => Mailer::connected()]);
    }

    public function saveTemplate(Request $request): RedirectResponse
    {
        $id = $request->integer('id') ?: null;
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('email_templates')->where('company_id', app(Tenant::class)->id())->ignore($id)], 'subject' => 'required|string|max:200', 'body' => 'required|string|max:10000']);
        foreach (['subject', 'body'] as $field) {
            if ($unknown = EmailText::unknown($data[$field])) {
                throw ValidationException::withMessages([$field => 'Packo does not know {'.implode('}, {', $unknown).'}. Choose from the list.']);
            }
        }
        $id ? EmailTemplate::findOrFail($id)->update($data) : EmailTemplate::create($data);

        return back()->with('success', 'Template saved.');
    }

    public function deleteTemplate(EmailTemplate $template): RedirectResponse
    {
        $template->delete();

        return back()->with('success', 'Template deleted.');
    }

    public function send(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $data = $request->validate(['subject' => 'required|string|max:200', 'body' => 'required|string|max:20000', 'attach' => 'array|max:5', 'attach.*' => ['string', 'regex:/^(quotation|invoice|receipt):\d+$/'], 'once' => 'nullable|uuid']);
        abort_unless(Mailer::connected(), 409, 'Email is not connected yet. An admin can connect it on the Connections page.');
        if (! $lead->email) {
            throw ValidationException::withMessages(['subject' => 'Add an email address to the lead first.']);
        }
        if ($unknown = EmailText::unknown($data['subject'].$data['body'])) {
            throw ValidationException::withMessages(['body' => 'Replace {'.implode('}, {', $unknown).'} with your own words before sending.']);
        }
        $files = [];
        foreach (array_unique($data['attach'] ?? []) as $item) {
            [$kind, $id] = explode(':', $item);
            $files += $this->file($lead, $kind, (int) $id);
        }
        $values = EmailText::lead($lead->load('owner'));
        // The page makes a new "once" code for every message, so a double click sends one email.
        $email = Mailer::queue($lead, EmailText::fill($data['subject'], $values), EmailText::fill($data['body'], $values), $files, isset($data['once']) ? "compose:{$data['once']}" : null);

        return $email ? back()->with('success', 'The email is on its way. The timeline shows when it has left.') : back()->with('error', 'This email cannot be sent. Check the address of the customer, and keep the attachments below 14 MB.');
    }

    /** @return array<string, string> file name => PDF */
    private function file(Lead $lead, string $kind, int $id): array
    {
        [$view, $data, $title] = match ($kind) {
            'quotation' => (function () use ($lead, $id) {
                $q = Quotation::where('lead_id', $lead->id)->with('lines')->findOrFail($id);

                return ['pdf.quotation', ['doc' => $q, 'watermark' => $q->status === 'draft' ? 'DRAFT' : null], 'Quotation '.$q->label()];
            })(),
            'invoice' => (function () use ($lead, $id) {
                $i = Invoice::where(['lead_id' => $lead->id, 'status' => 'issued'])->with(['lines', 'original', 'move'])->findOrFail($id);

                return ['pdf.invoice', ['doc' => $i], ($i->type === 'credit_note' ? 'Credit note ' : 'Invoice ').$i->number];
            })(),
            'receipt' => (function () use ($lead, $id) {
                $p = Payment::where('lead_id', $lead->id)->whereNull('voided_at')->with(['allocations.invoice', 'lead'])->findOrFail($id);

                return ['pdf.receipt', ['payment' => $p], ($p->kind === 'refund' ? 'Refund ' : 'Receipt ').$p->number];
            })(),
        };

        return [preg_replace('/[^A-Za-z0-9\-]+/', '-', $title).'.pdf' => Pdf::make($view, [...$data, 'title' => $title])];
    }

    public function again(Email $email): RedirectResponse
    {
        $this->allow($email->lead);

        return Mailer::again($email) ? back()->with('success', 'Trying again.') : back()->with('error', 'This email is already sent or on its way.');
    }
}
