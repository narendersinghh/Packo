<?php

namespace Tests\Feature;

use App\Models\Move;
use App\Models\Survey;
use App\Models\Task;
use App\Models\User;
use App\Services\Ics;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CalendarFeedTest extends TestCase
{
    private function address(User $user, array $data = []): string
    {
        return parse_url($this->on($user)->post('/calendar-feed', $data)->getSession()->get('link'), PHP_URL_PATH);
    }

    private function read(string $path)
    {
        auth()->logout();
        app(Tenant::class)->set(null);

        return $this->get($path);
    }

    /** Joins folded lines again, as a calendar does. */
    private function lines(string $ics): array
    {
        return explode("\r\n", str_replace("\r\n ", '', $ics));
    }

    public function test_it_shows_my_tasks_surveys_and_jobs_without_phones_or_prices(): void
    {
        $lead = $this->lead(['pickup_address' => 'House 4, Sector 9; near park', 'value_paise' => 7777700]);
        Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->sales->id, 'title' => 'Call +91 90000 00001 or 9000000001, offer Rs. 45,000 or ₹50k, 3rd floor', 'due_at' => today()->addDay()->setTime(11, 0)]);
        Task::create(['assignee_id' => $this->admin->id, 'title' => 'Not mine', 'due_at' => now()->addDay()]);
        Survey::create(['lead_id' => $lead->id, 'surveyor_id' => $this->sales->id, 'scheduled_at' => today()->addDays(2)->setTime(16, 30)]);
        Move::create(['lead_id' => $lead->id, 'number' => 'JOB/1', 'loading_date' => today()->addDays(3)]);
        $path = $this->address($this->sales);
        $this->assertStringNotContainsString(basename($path, '.ics'), json_encode(DB::table('calendar_feeds')->get()));

        $r = $this->read($path)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
        $lines = $this->lines($r->getContent());
        $this->assertContains('SUMMARY:Call … or …\, offer … or …\, 3rd floor: Asha Nair', $lines);
        // 11:00 in India is 05:30 in UTC.
        $this->assertContains('DTSTART:'.today()->addDay()->format('Ymd').'T053000Z', $lines);
        $this->assertContains('DTSTART:'.today()->addDays(2)->format('Ymd').'T110000Z', $lines);
        $this->assertContains('LOCATION:House 4\, Sector 9\; near park\, Gurugram', $lines);
        $this->assertContains('DTSTART;VALUE=DATE:'.today()->addDays(3)->format('Ymd'), $lines);
        $this->assertContains('DTEND;VALUE=DATE:'.today()->addDays(4)->format('Ymd'), $lines);
        $all = implode("\n", $lines);
        foreach (['9000000001', '90000 00001', '45,000', '77777', 'Not mine'] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
    }

    public function test_long_and_strange_text_is_written_by_the_rules(): void
    {
        $ics = new Ics('Packo');
        $ics->add('a@packo', str_repeat('आशा नायर, ', 20)."line\r\nBEGIN:VEVENT", Carbon::parse('2026-12-24 23:45', 'Asia/Kolkata'), null, now(), 'https://example.com/1');
        foreach (explode("\r\n", (string) $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $lines = $this->lines((string) $ics);
        $this->assertContains('SUMMARY:'.str_repeat('आशा नायर\, ', 20).'line\nBEGIN:VEVENT', $lines);
        $this->assertContains('DTSTART:20261224T181500Z', $lines);
        $this->assertCount(1, array_keys($lines, 'BEGIN:VEVENT'));
    }

    public function test_the_address_can_be_replaced_and_stops_with_the_account(): void
    {
        $this->on($this->sales)->get('/calendar-feed')->assertOk();
        $old = $this->address($this->sales);
        $new = $this->address($this->sales);
        $this->read($old)->assertNotFound();
        $this->read($new)->assertOk();
        $this->sales->update(['active' => false]);
        $this->read($new)->assertNotFound();
        $this->sales->update(['active' => true]);
        $this->read($new)->assertOk();
        $this->on($this->sales->fresh())->delete('/calendar-feed');
        $this->read($new)->assertNotFound();
    }

    public function test_the_team_view_is_for_managers_and_stays_in_the_company(): void
    {
        $lead = $this->lead();
        Move::create(['lead_id' => $lead->id, 'number' => 'JOB/1', 'loading_date' => today()]);
        $this->assertStringContainsString('JOB/1', $this->read($this->address($this->admin, ['team' => true]))->getContent());
        $this->assertStringNotContainsString('JOB/1', $this->read($this->address($this->admin))->getContent());
        $other = $this->on($this->admin)->user('sales', 'other@first.test');
        $this->assertStringNotContainsString('JOB/1', $this->read($this->address($other, ['team' => true]))->getContent());
        $second = $this->company('Second Movers', 'admin@second.test');
        $this->assertStringNotContainsString('JOB/1', $this->read($this->address($second, ['team' => true]))->getContent());
    }
}
