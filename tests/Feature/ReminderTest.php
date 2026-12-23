<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Email;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\ReminderLog;
use App\Models\ReminderRule;
use App\Services\Reminders;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setTime(12, 0));
        Queue::fake();
        Connection::create(['provider' => 'email', 'active' => true, 'config' => ['host' => 'smtp.example.com']]);
    }

    private function invoice(Lead $lead, int $dueIn, int $issuedAgo = 30): Invoice
    {
        $invoice = Invoice::create(['lead_id' => $lead->id, 'type' => 'invoice', 'status' => 'issued', 'number' => 'INV/T/'.$lead->id, 'issue_date' => today()->subDays($issuedAgo), 'issued_at' => now()->subDays($issuedAgo), 'due_date' => today()->addDays($dueIn),
            'customer_name' => $lead->name, 'place_of_supply' => '06', 'total_paise' => 1000000, 'taxable_paise' => 1000000, 'balance_paise' => 1000000]);

        return $invoice;
    }

    private function step(int $days, array $more = []): ReminderRule
    {
        return ReminderRule::create(['days' => $days, 'channel' => 'email', 'subject' => 'Invoice {invoice}', 'body' => 'Dear {customer}, {balance} is due on {due_date}. {pay_link}', ...$more]);
    }

    public function test_each_step_is_sent_once_on_the_right_day_and_stops_when_paid(): void
    {
        $this->step(-3);
        $this->step(2);
        $lead = $this->lead(['email' => 'asha@example.com']);
        $invoice = $this->invoice($lead, 4);
        Reminders::run();
        $this->assertSame(0, ReminderLog::count());
        $this->travel(1)->days();
        Reminders::run();
        Reminders::run();
        $this->assertSame([-3], ReminderLog::pluck('days')->all());
        $this->assertSame(1, Email::count());
        $this->assertSame('Dear Asha Nair, ₹10,000 is due on '.$invoice->due_date->format('d M Y').'. ', Email::first()->body);
        // Deleting a step and adding it again does not send it again.
        ReminderRule::where('days', -3)->delete();
        $this->step(-3);
        Reminders::run();
        $this->assertSame(1, Email::count());

        $this->travel(5)->days();
        $invoice->update(['balance_paise' => 0]);
        Reminders::run();
        $this->assertSame(1, ReminderLog::count());
        $invoice->update(['balance_paise' => 500]);
        Reminders::run();
        $this->assertSame([-3, 2], ReminderLog::orderBy('id')->pluck('days')->all());
    }

    public function test_quiet_hours_the_off_switch_and_old_invoices(): void
    {
        $this->step(1);
        $lead = $this->lead(['email' => 'asha@example.com']);
        $this->invoice($lead, -1);
        $this->travelTo(today()->setTime(22, 0));
        Reminders::run();
        $this->travelTo(today()->setTime(12, 0));
        $this->on($this->sales)->post("/leads/{$lead->id}/reminders", ['off' => true])->assertRedirect();
        Reminders::run();
        $this->assertSame(0, ReminderLog::count());
        $this->post("/leads/{$lead->id}/reminders", ['off' => false]);

        // Long overdue, or issued only today: a new step does not surprise these customers.
        $this->invoice($this->lead(['phone' => '9000000002', 'email' => 'b@example.com']), -20);
        $this->invoice($this->lead(['phone' => '9000000003', 'email' => 'c@example.com']), -2, 0);
        Reminders::run();
        $this->assertSame([$lead->id], ReminderLog::pluck('lead_id')->all());
    }

    public function test_only_the_latest_of_several_steps_is_sent(): void
    {
        array_map($this->step(...), [0, 1, 2]);
        $this->invoice($this->lead(['email' => 'asha@example.com']), -2);
        Reminders::run();
        Reminders::run();
        $this->assertSame([2], ReminderLog::pluck('days')->all());
    }

    public function test_a_reminder_that_could_not_go_out_says_why(): void
    {
        ReminderRule::create(['days' => 0, 'channel' => 'whatsapp', 'template' => 'payment_reminder']);
        $this->step(0);
        $this->invoice($this->lead(), 0);
        Reminders::run();
        $this->assertSame(['The customer has no email address.', 'WhatsApp is not connected.'], ReminderLog::orderBy('channel')->pluck('error')->all());
        $this->get('/reminders')->assertOk()->assertSee('WhatsApp is not connected.');
        // Tried again later, three times at most.
        foreach (range(1, 5) as $i) {
            $this->travel(3)->hours();
            $this->travelTo(now()->setTime(12, 0)->addMinutes($i));
            ReminderLog::query()->toBase()->update(['updated_at' => now()->subHours(3)]);
            Reminders::run();
        }
        $this->assertSame([3, 3], ReminderLog::pluck('attempts')->all());
    }

    public function test_rules_are_checked_and_kept_apart(): void
    {
        $rule = ['channel' => 'email', 'days' => 7, 'subject' => 'S', 'body' => '{balance}', 'active' => true];
        $this->post('/reminders', $rule)->assertSessionHasNoErrors();
        $this->post('/reminders', $rule)->assertSessionHasErrors('days');
        $this->post('/reminders', [...$rule, 'days' => 8, 'body' => '{balnce}'])->assertSessionHasErrors('body');
        $this->post('/reminders', ['channel' => 'whatsapp', 'days' => 1])->assertSessionHasErrors('template');
        $this->post('/reminders/hours', ['from' => '18:00', 'to' => '09:00'])->assertSessionHasErrors('to');
        $this->post('/reminders/hours', ['from' => '09:00', 'to' => '18:00'])->assertSessionHasNoErrors();
        $id = ReminderRule::value('id');
        $this->on($this->sales)->get('/reminders')->assertForbidden();
        $this->post('/reminders', $rule)->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'))->delete("/reminders/{$id}")->assertNotFound();
        $this->post('/reminders', $rule)->assertSessionHasNoErrors();
    }
}
