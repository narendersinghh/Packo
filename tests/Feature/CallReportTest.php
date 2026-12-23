<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Lead;
use App\Services\CallReport;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CallReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-28 12:00:00'));
    }

    private function called(Lead $lead, int $user, string $at, array $data = []): void
    {
        Call::create(['lead_id' => $lead->id, 'user_id' => $user, 'phone' => $lead->phone, 'outcome' => 'connected', 'duration_sec' => 60, 'started_at' => $at, ...$data]);
    }

    private function booked(string $phone, string $at, int $value): Lead
    {
        $lead = $this->lead(['phone' => $phone, 'value_paise' => $value]);
        $lead->update(['booked_at' => $at]);

        return $lead;
    }

    public function test_a_booking_goes_to_the_last_person_who_spoke_in_the_30_days_before(): void
    {
        $other = $this->user('sales', 'other@first.test');
        $a = $this->booked('9000000011', '2026-12-20 10:00:00', 100000);
        $this->called($a, $this->sales->id, '2026-12-10 10:00:00');
        $this->called($a, $other->id, '2026-12-19 10:00:00');
        $this->called($a, $this->sales->id, '2026-12-20 09:00:00', ['outcome' => 'no_answer', 'duration_sec' => 0]);
        $this->called($a, $this->sales->id, '2026-12-21 09:00:00');
        $b = $this->booked('9000000012', '2026-12-22 10:00:00', 200000);
        $this->called($b, $this->sales->id, '2026-11-20 10:00:00');
        // Spoken to before the period began, booked inside it: the booking counts, and conversion does not.
        $c = $this->booked('9000000013', '2026-12-24 10:00:00', 300000);
        $this->called($c, $this->sales->id, '2026-11-28 10:00:00');
        $this->called($c, $this->sales->id, '2026-12-26 10:00:00', ['direction' => 'incoming', 'outcome' => 'missed', 'duration_sec' => 0]);

        $people = (new CallReport([Carbon::parse('2026-12-01'), now()]))->people()->keyBy('user_id');
        $them = $people[$other->id];
        $this->assertSame([1, 100000, 1, 1, 100.0], [$them['bookings'], $them['value'], $them['reached'], $them['converted'], $them['conversion']]);
        $me = $people[$this->sales->id];
        $this->assertSame([1, 300000, 1, 0, 0.0, 1, 3, 4], [$me['bookings'], $me['value'], $me['reached'], $me['converted'], $me['conversion'], $me['missed'], $me['made'], $me['calls']]);
    }

    public function test_the_page_shows_hours_and_trend_and_keeps_sales_staff_to_their_own_figures(): void
    {
        $lead = $this->lead();
        $this->called($lead, $this->sales->id, '2026-12-28 11:15:00');
        $this->called($lead, $this->admin->id, '2026-12-27 16:00:00', ['outcome' => 'busy']);
        foreach (['today', '7d', '30d', 'month', 'last_month', 'year'] as $period) {
            $this->on($this->admin)->get("/reports/calls?period={$period}")->assertOk();
        }
        $this->get('/reports/calls?period=7d')->assertInertia(fn ($p) => $p->component('Calls/Report', false)->has('people', 2)->has('trend.days', 7)->where('trend.days.6.connected', 1)
            ->where('hours', fn ($h) => collect($h)->contains(fn ($x) => $x['day'] === 0 && $x['hour'] === 11 && $x['calls'] === 1))->has('board', 2)->has('board.0.value'));
        $this->get("/reports/calls?person={$this->admin->id}")->assertInertia(fn ($p) => $p->has('people', 1)->where('people.0.user_id', $this->admin->id));
        $this->on($this->sales)->get("/reports/calls?person={$this->admin->id}")->assertInertia(fn ($p) => $p->has('people', 1)->where('people.0.user_id', $this->sales->id)->has('board', 2)->missing('board.0.value'));
    }

    public function test_an_admin_hides_the_leaderboard_from_sales_staff(): void
    {
        $manager = $this->user('manager', 'manager@first.test');
        $this->on($this->sales)->post('/reports/calls/leaderboard', ['hidden' => true])->assertForbidden();
        $this->on($manager)->post('/reports/calls/leaderboard', ['hidden' => true])->assertForbidden();
        $this->on($this->admin)->post('/reports/calls/leaderboard', ['hidden' => true])->assertSessionHas('success');
        $this->on($this->sales->fresh())->get('/reports/calls')->assertInertia(fn ($p) => $p->where('board', null)->where('boardHidden', true));
        $this->on($manager->fresh())->get('/reports/calls')->assertInertia(fn ($p) => $p->has('board'));
        $this->assertTrue($this->admin->company->fresh()->setting('auto_assign'));
    }

    public function test_other_companies_are_not_counted(): void
    {
        $lead = $this->booked('9000000011', '2026-12-20 10:00:00', 100000);
        $this->called($lead, $this->sales->id, '2026-12-19 10:00:00');
        $this->on($this->company('Second Movers', 'admin@second.test'))->get('/reports/calls')->assertInertia(fn ($p) => $p->has('people', 0)->has('board', 0));
    }
}
