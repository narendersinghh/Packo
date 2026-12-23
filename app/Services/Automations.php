<?php

namespace App\Services;

use App\Jobs\StartAutomations;
use App\Models\Automation;
use App\Models\Lead;
use App\Support\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Tells the automations that something happened to a lead. Never throws, so it is safe to call anywhere. */
class Automations
{
    /** What can start an automation. "after" means the lead is normally booked by then. */
    public const TRIGGERS = [
        'lead_created' => 'A new lead arrives', 'stage_changed' => 'A lead moves to a stage', 'quotation_sent' => 'A quotation is sent', 'quotation_accepted' => 'A quotation is accepted',
        'payment_received' => 'A payment is received', 'job_status' => 'A job changes its status', 'delivered' => 'The goods are delivered', 'feedback' => 'The customer rates the move', 'whatsapp_received' => 'The customer writes on WhatsApp', 'call_missed' => 'A call from the customer is missed',
        'follow_up_missed' => 'A follow-up is missed', 'move_date' => 'The moving date is some days away', 'no_activity' => 'Nothing happened on a lead for some days',
    ];

    /** Found by the clock, not by something a person does. */
    public const TIMED = ['follow_up_missed', 'move_date', 'no_activity'];

    /** The automations that led to what is happening right now. One of them never starts again from its own work. */
    private static array $chain = [];

    private static bool $quiet = false;

    /**
     * @param  string  $trigger  such as lead_created, stage_changed, quotation_sent, quotation_accepted, payment_received, job_status, delivered, feedback, whatsapp_received, call_missed
     * @param  array  $data  'key' names this one happening, so a repeated call starts nothing twice. stage_changed has 'stage_id', job_status has 'status'.
     */
    public static function fire(string $trigger, Lead $lead, array $data = []): void
    {
        try {
            if (self::$quiet || ! in_array($trigger, self::active(), true)) {
                return;
            }
            $job = new StartAutomations($trigger, $lead->id, $data + ['key' => (string) Str::ulid()], self::$chain);
            // Only once the change is really saved. The work itself is done in the background.
            DB::afterCommit(function () use ($job) {
                try {
                    dispatch($job);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Do something without starting automations, for example adding hundreds of old leads from a file. */
    public static function quietly(callable $work): mixed
    {
        $before = self::$quiet;
        self::$quiet = true;
        try {
            return $work();
        } finally {
            self::$quiet = $before;
        }
    }

    /** Remember which automations are at work while this runs. */
    public static function within(array $chain, callable $work): mixed
    {
        $before = self::$chain;
        self::$chain = $chain;
        try {
            return $work();
        } finally {
            self::$chain = $before;
        }
    }

    /** Triggers that a switched-on automation waits for. Kept in the cache, because this is asked on every change. */
    public static function active(): array
    {
        return Cache::remember('automations:'.app(Tenant::class)->company()->id, 3600, fn () => Automation::where('active', true)->distinct()->pluck('trigger')->all());
    }

    public static function forget(int $companyId): void
    {
        Cache::forget("automations:{$companyId}");
    }

    /** Ready-made examples. Choosing one makes a copy that is switched off. */
    public static function examples(): array
    {
        $before = ['booked', 'lost'];

        return [
            ['key' => 'welcome', 'name' => 'Answer every new enquiry', 'about' => 'Thanks the customer by email at once, and gives the owner a task to call within the hour.', 'trigger' => 'lead_created', 'stops' => $before, 'steps' => [
                ['do' => 'email', 'subject' => 'Your move with {company}', 'body' => "Hello {name},\n\nThank you for your enquiry. We will call you soon to understand your move and give you a price.\n\n{company}"],
                ['do' => 'task', 'title' => 'Call the new lead', 'type' => 'Call', 'priority' => 'high', 'hours' => 1, 'user' => 'owner']]],
            ['key' => 'quotation', 'name' => 'Follow up after a quotation', 'about' => 'Reminds the owner to call after 1 day and after 3 more days, until the customer books or says no.', 'trigger' => 'quotation_sent', 'stops' => $before, 'steps' => [
                ['do' => 'wait', 'amount' => 1, 'unit' => 'days'], ['do' => 'task', 'title' => 'Ask what the customer thinks of the quotation', 'type' => 'Call', 'priority' => 'high', 'hours' => 4, 'user' => 'owner'],
                ['do' => 'wait', 'amount' => 3, 'unit' => 'days'], ['do' => 'task', 'title' => 'Second call about the quotation', 'type' => 'Call', 'priority' => 'medium', 'hours' => 4, 'user' => 'owner']]],
            ['key' => 'quiet', 'name' => 'Wake up forgotten leads', 'about' => 'When nothing happened on an open lead for 5 days, the owner gets a task and the lead gets a tag.', 'trigger' => 'no_activity', 'settings' => ['days' => 5], 'repeats' => true, 'stops' => $before, 'steps' => [
                ['do' => 'task', 'title' => 'Nothing happened for 5 days: call or close this lead', 'type' => 'Follow up', 'priority' => 'medium', 'hours' => 8, 'user' => 'owner'], ['do' => 'tag', 'tag' => 'Quiet']]],
            ['key' => 'missed', 'name' => 'Missed follow-up', 'about' => 'When a follow-up is 2 hours late, the owner gets an urgent task.', 'trigger' => 'follow_up_missed', 'settings' => ['hours' => 2], 'repeats' => true, 'stops' => $before, 'steps' => [
                ['do' => 'task', 'title' => 'Follow-up missed: call now', 'type' => 'Follow up', 'priority' => 'urgent', 'hours' => 1, 'user' => 'owner']]],
            ['key' => 'move', 'name' => 'Get ready for the move', 'about' => 'Two days before the moving date of a booked lead, the owner confirms the time, address and payment.', 'trigger' => 'move_date', 'settings' => ['days' => 2], 'conditions' => [['field' => 'booked', 'op' => 'is', 'value' => 'yes']], 'stops' => ['lost'], 'steps' => [
                ['do' => 'task', 'title' => 'Confirm time, address and payment for the move', 'type' => 'Call', 'priority' => 'high', 'hours' => 3, 'user' => 'owner']]],
            ['key' => 'thanks', 'name' => 'After the delivery', 'about' => 'One day after delivery, the owner asks whether everything arrived well.', 'trigger' => 'job_status', 'settings' => ['status' => 'delivered'], 'stops' => [], 'steps' => [
                ['do' => 'wait', 'amount' => 1, 'unit' => 'days'], ['do' => 'task', 'title' => 'Ask whether everything arrived well', 'type' => 'Call', 'priority' => 'medium', 'hours' => 6, 'user' => 'owner']]],
            ['key' => 'rate', 'name' => 'Ask for feedback', 'about' => 'One day after delivery, the customer gets an email with a private link to rate the move.', 'trigger' => 'delivered', 'stops' => [], 'steps' => [
                ['do' => 'wait', 'amount' => 1, 'unit' => 'days'], ['do' => 'email', 'subject' => 'How was your move with {company}?', 'body' => "Hello {name},\n\nWe hope you are settling in well. Please tell us how your move went. It takes less than a minute:\n{feedback_link}\n\n{company}"]]],
        ];
    }
}
