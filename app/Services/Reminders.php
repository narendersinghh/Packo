<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\ReminderLog;
use App\Models\ReminderRule;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Reminds customers about unpaid invoices. Each step goes out once for each invoice, and never after it is paid. */
class Reminders
{
    /** A step that was missed, for example because the server was down, is still sent for this many days. Older ones are left out. */
    private const LATE_DAYS = 2;

    private const TRIES = 3;

    public const HOURS = ['from' => '10:00', 'to' => '19:00'];

    public static function hours(): array
    {
        return [...self::HOURS, ...(app(Tenant::class)->company()->setting('reminder_hours') ?? [])];
    }

    public static function quiet(): bool
    {
        $now = now(config('app.timezone'))->format('H:i');

        return $now < self::hours()['from'] || $now >= self::hours()['to'];
    }

    /** Invoices whose step falls on today, or up to two days ago. */
    private static function waiting(ReminderRule $rule)
    {
        $day = today()->subDays($rule->days);

        return Invoice::where(['invoices.type' => 'invoice', 'invoices.status' => 'issued'])->where('invoices.balance_paise', '>', 0)
            ->whereBetween('invoices.due_date', [$day->copy()->subDays(self::LATE_DAYS)->toDateString(), $day->toDateString()])
            // An invoice issued after the day of the step does not start with a late reminder.
            ->whereRaw('date(invoices.issued_at) <= date_add(invoices.due_date, interval ? day)', [$rule->days])
            ->whereHas('lead', fn ($q) => $q->where('no_reminders', false))
            ->whereNotExists(fn ($q) => $q->from('reminder_logs')->whereColumn('reminder_logs.invoice_id', 'invoices.id')->where(['reminder_logs.days' => $rule->days, 'reminder_logs.channel' => $rule->channel])
                ->where(fn ($q) => $q->where('reminder_logs.status', '!=', 'failed')->orWhere('reminder_logs.attempts', '>=', self::TRIES)->orWhere('reminder_logs.updated_at', '>', now()->subHours(2))))
            // After a later step has gone out, an earlier one would only confuse. New rules start at the latest step for the same reason.
            ->whereNotExists(fn ($q) => $q->from('reminder_logs')->whereColumn('reminder_logs.invoice_id', 'invoices.id')->where('reminder_logs.channel', $rule->channel)->where('reminder_logs.days', '>', $rule->days));
    }

    public static function run(): void
    {
        if (self::quiet()) {
            return;
        }
        foreach (ReminderRule::where('active', true)->orderByDesc('days')->get() as $rule) {
            foreach (self::waiting($rule)->orderBy('invoices.id')->limit(200)->pluck('invoices.id') as $id) {
                try {
                    self::step($rule, $id);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }

    private static function step(ReminderRule $rule, int $invoiceId): void
    {
        // Read again now: the customer may have paid while earlier reminders went out.
        $invoice = Invoice::with('lead.owner')->find($invoiceId);
        if (! $invoice?->lead || $invoice->balance_paise <= 0 || $invoice->lead->no_reminders) {
            return;
        }
        $key = ['invoice_id' => $invoice->id, 'days' => $rule->days, 'channel' => $rule->channel];
        // Claim the step before sending. If the program stops right after this, nothing is sent twice.
        $new = ReminderLog::query()->toBase()->insertOrIgnore([...$key, 'company_id' => $invoice->company_id, 'lead_id' => $invoice->lead_id, 'balance_paise' => $invoice->balance_paise, 'status' => 'sending', 'attempts' => 1, 'created_at' => now(), 'updated_at' => now()]);
        if (! $new && ! ReminderLog::where($key)->where('status', 'failed')->where('attempts', '<', self::TRIES)->update(['status' => 'sending', 'attempts' => DB::raw('attempts + 1'), 'balance_paise' => $invoice->balance_paise])) {
            return;
        }
        $log = ReminderLog::where($key)->firstOrFail();
        [$error, $email] = $rule->channel === 'email' ? self::email($rule, $invoice, $log) : [self::whatsapp($rule, $invoice), null];
        $log->update(['status' => $error ? 'failed' : 'sent', 'error' => $error, 'email_id' => $email]);
        if (! $error && $rule->channel === 'whatsapp') {
            $invoice->lead->log('payment', "Payment reminder for {$invoice->number} sent by WhatsApp");
        }
    }

    private static function email(ReminderRule $rule, Invoice $invoice, ReminderLog $log): array
    {
        if (! Mailer::connected()) {
            return ['Email is not connected.', null];
        }
        if (! $invoice->lead->email) {
            return ['The customer has no email address.', null];
        }
        $values = EmailText::lead($invoice->lead) + EmailText::invoice($invoice, str_contains($rule->body, '{pay_link}') ? self::payLink($invoice) : '');
        $email = Mailer::queue($invoice->lead, EmailText::fill($rule->subject, $values), EmailText::fill($rule->body, $values), [], "reminder:{$invoice->id}:{$rule->days}", $invoice->id);

        return $email ? [null, $email->id] : ['The email address of the customer is not correct.', null];
    }

    private static function whatsapp(ReminderRule $rule, Invoice $invoice): ?string
    {
        if (! WhatsApp::connected()) {
            return 'WhatsApp is not connected.';
        }
        $sent = WhatsApp::template($invoice->lead, (string) $rule->template, [$invoice->lead->name, $invoice->number, India::money($invoice->balance_paise), $invoice->due_date->format('d M Y')]);

        return $sent ? null : "WhatsApp could not send the template {$rule->template}. It may not be approved, or the customer opted out.";
    }

    private static function payLink(Invoice $invoice): string
    {
        try {
            return PayLinks::connected() ? (string) PayLinks::create($invoice->lead, $invoice->balance_paise, $invoice)->url : '';
        } catch (ValidationException) {
            return ''; // The reminder still goes out, without the link.
        }
    }
}
