<?php

namespace App\Slots\Lead;

use App\Models\Email;
use App\Models\EmailTemplate;
use App\Models\Lead;
use App\Services\EmailText;
use App\Services\Mailer;

class Emails
{
    public static function data(Lead $lead): ?array
    {
        $connected = Mailer::connected();
        $emails = Email::where('lead_id', $lead->id)->with('user:id,name')->latest('id')->limit(20)->get();
        if (! $connected && $emails->isEmpty()) {
            return auth()->user()?->isAdmin() ? ['connected' => false, 'emails' => []] : null;
        }
        if ($connected) {
            EmailText::starters(); // Sales people cannot open the templates page, and would find an empty list here.
        }

        return [
            'connected' => $connected, 'to' => $lead->email, 'values' => EmailText::lead($lead->loadMissing('owner')), 'variables' => EmailText::LEAD,
            'templates' => $connected ? EmailTemplate::orderBy('name')->get(['id', 'name', 'subject', 'body']) : [],
            'files' => [
                ...$lead->quotations()->whereNotIn('status', ['superseded', 'rejected'])->latest('id')->limit(5)->get()->map(fn ($q) => ["quotation:{$q->id}", 'Quotation '.$q->label().($q->status === 'draft' ? ' (draft)' : '')]),
                ...$lead->invoices()->where('status', 'issued')->latest('id')->limit(5)->get()->map(fn ($i) => ["invoice:{$i->id}", ($i->type === 'credit_note' ? 'Credit note ' : 'Invoice ').$i->number]),
                ...$lead->payments()->whereNull('voided_at')->latest('id')->limit(5)->get()->map(fn ($p) => ["receipt:{$p->id}", ($p->kind === 'refund' ? 'Refund ' : 'Receipt ').$p->number]),
            ],
            'emails' => $emails->map(fn ($e) => [...$e->only('id', 'to', 'subject', 'body', 'status', 'error', 'created_at', 'sent_at'), 'files' => array_column($e->files ?? [], 'name'), 'by' => $e->user?->name]),
        ];
    }
}
