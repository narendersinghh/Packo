<?php

namespace App\Services;

use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\Lead;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Fills {names} in email templates and payment reminders with details of the lead. */
class EmailText
{
    public const LEAD = ['customer' => 'Customer name', 'lead_number' => 'Lead number', 'from_city' => 'Pickup city', 'to_city' => 'Drop city', 'move_date' => 'Move date', 'company' => 'Your company name', 'company_phone' => 'Your company phone', 'owner' => 'Name of the lead owner'];

    public const INVOICE = ['invoice' => 'Invoice number', 'balance' => 'Balance to pay', 'total' => 'Invoice total', 'due_date' => 'Due date', 'pay_link' => 'Razorpay link for the balance'];

    /** Names in the text that Packo does not know, so that a customer never gets an email with {nmae} in it. */
    public static function unknown(string $text, bool $invoice = false): array
    {
        preg_match_all('/\{([a-z_]+)\}/i', $text, $m);

        return array_values(array_diff(array_unique($m[1]), array_keys(self::LEAD + ($invoice ? self::INVOICE : []))));
    }

    public static function fill(string $text, array $values): string
    {
        // Filled in one pass, so a customer called "{balance}" stays exactly that.
        return preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $values) ? (string) $values[$m[1]] : $m[0], $text);
    }

    public static function lead(Lead $lead): array
    {
        $company = app(Tenant::class)->company();

        return ['customer' => $lead->name, 'lead_number' => $lead->number, 'from_city' => $lead->pickup_city ?? '', 'to_city' => $lead->drop_city ?? '', 'move_date' => $lead->move_date?->format('d M Y') ?? 'to be confirmed',
            'company' => $company->name, 'company_phone' => $company->phone ?? '', 'owner' => $lead->owner?->name ?? $company->name];
    }

    public static function invoice(Invoice $invoice, string $payLink = ''): array
    {
        return ['invoice' => $invoice->number, 'balance' => India::money(max(0, $invoice->balance_paise)), 'total' => India::money($invoice->total_paise), 'due_date' => $invoice->due_date?->format('d M Y') ?? '', 'pay_link' => $payLink];
    }

    /** Starting templates, made the first time somebody opens them. Deleted ones do not come back. */
    public static function starters(): void
    {
        $company = app(Tenant::class)->company();
        if ($company->setting('email_templates_made')) {
            return;
        }
        DB::transaction(function () use ($company) {
            $settings = $company->newQuery()->lockForUpdate()->findOrFail($company->id)->settings ?? [];
            if (empty($settings['email_templates_made'])) {
                foreach ([
                    ['Send quotation', 'Your moving quotation from {company}', "Hello {customer},\n\nThank you for asking {company} about your move from {from_city} to {to_city}. The quotation is attached.\n\nMove date: {move_date}\n\nReply to this email or call {company_phone} with any question.\n\n{owner}\n{company}"],
                    ['Booking confirmed', 'Your move is booked with {company}', "Hello {customer},\n\nYour move from {from_city} to {to_city} is booked for {move_date}. We will call you before that day to confirm the time.\n\n{owner}\n{company}\n{company_phone}"],
                    ['Send invoice', 'Invoice from {company}', "Hello {customer},\n\nThe invoice for your move is attached. Thank you for choosing {company}.\n\n{owner}\n{company}\n{company_phone}"],
                ] as [$name, $subject, $body]) {
                    EmailTemplate::firstOrCreate(['name' => $name], ['subject' => $subject, 'body' => $body]);
                }
                $company->updateQuietly(['settings' => [...$settings, 'email_templates_made' => true]]);
            }
        });
    }
}
