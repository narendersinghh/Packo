<?php

namespace Tests\Feature;

use App\Models\AcceptedWarning;
use App\Models\AuditLog;
use App\Models\ConditionReport;
use App\Models\JobVehicle;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Survey;
use App\Models\Task;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\Vendor;
use App\Models\VendorCharge;
use App\Models\Worker;
use App\Services\Assignments;
use App\Services\OperationsReminders;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssignmentTest extends TestCase
{
    private function job(?Lead $lead = null, array $data = []): Move
    {
        $lead ??= $this->lead(['phone' => '90000'.random_int(10000, 99999)]);

        return Move::create(['lead_id' => $lead->id, 'number' => 'JOB/T/'.Move::count(), 'loading_date' => '2027-03-05', 'delivery_date' => '2027-03-08', ...$data]);
    }

    private function truck(string $number = 'HR55AB1234', array $data = []): Vehicle
    {
        return Vehicle::create(['number' => $number, 'type' => 'Tata 407', 'capacity_cft' => 600, 'capacity_kg' => 2500, ...$data]);
    }

    private function worker(string $name, string $role = 'packer', array $data = []): Worker
    {
        return Worker::create(['name' => $name, 'role' => $role, 'day_rate_paise' => 80000, ...$data]);
    }

    private function form(Move $move, array $vehicles, array $crew = [], array $more = []): array
    {
        $dates = ['from_date' => '2027-03-05', 'to_date' => '2027-03-08'];

        return ['vehicles' => array_map(fn ($v) => [...$dates, ...$v], $vehicles), 'crew' => array_map(fn ($w) => [...$dates, ...$w], $crew), 'version' => Assignments::version(Assignments::current($move->fresh())), ...$more];
    }

    public function test_assigning_fills_the_job_and_plan_edits_do_not_undo_it(): void
    {
        [$job, $truck, $driver, $packer] = [$this->job(), $this->truck(), $this->worker('Mohan', 'driver', ['phone' => '9000000077']), $this->worker('Suresh')];
        $this->on($this->sales);
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id]], [['worker_id' => $packer->id]]))->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame(['HR55AB1234', 'Mohan', '9000000077', 'Suresh'], [$job->vehicle_number, $job->driver_name, $job->driver_phone, $job->crew]);

        // The plan form still sends its own old values.
        $this->put("/jobs/{$job->id}", ['loading_date' => '2027-03-05', 'delivery_date' => '2027-03-08', 'vehicle_number' => '', 'driver_name' => 'Typed', 'crew' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['HR55AB1234', 'Mohan', 'Suresh'], [$job->fresh()->vehicle_number, $job->fresh()->driver_name, $job->fresh()->crew]);

        $this->put("/jobs/{$job->id}/assignment", $this->form($job, []))->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [$job->fresh()->vehicle_number, $job->fresh()->driver_name, $job->fresh()->crew]);
        // Without an assignment, typed values stay.
        $this->put("/jobs/{$job->id}", ['vehicle_number' => 'DL01X1'])->assertSessionHasNoErrors();
        $this->assertSame('DL01X1', $job->fresh()->vehicle_number);
    }

    public function test_a_clash_stops_sales_and_needs_a_reason_from_a_manager(): void
    {
        [$truck, $driver] = [$this->truck(), $this->worker('Mohan', 'driver')];
        [$first, $second] = [$this->job(), $this->job()];
        $this->put("/jobs/{$first->id}/assignment", $this->form($first, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id]]))->assertSessionHasNoErrors();

        $form = $this->form($second, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id, 'from_date' => '2027-03-08', 'to_date' => '2027-03-10']]);
        $warnings = $this->postJson("/jobs/{$second->id}/assignment/check", $form)->assertOk()->json('warnings');
        $strong = array_values(array_filter($warnings, fn ($w) => $w['strong']));
        $this->assertCount(2, $strong);
        $this->assertStringContainsString($first->number, $strong[0]['text']);

        $this->on($this->sales)->put("/jobs/{$second->id}/assignment", [...$form, 'accept' => array_column($strong, 'key'), 'reason' => 'x'])->assertSessionHasErrors('warnings');
        $this->on($this->admin);
        $this->put("/jobs/{$second->id}/assignment", $form)->assertSessionHasErrors('warnings');
        $this->put("/jobs/{$second->id}/assignment", [...$form, 'accept' => [$strong[0]['key']], 'reason' => 'Evening trip'])->assertSessionHasErrors('warnings');
        $this->put("/jobs/{$second->id}/assignment", [...$form, 'accept' => array_column($strong, 'key')])->assertSessionHasErrors('reason');
        $this->assertSame(1, JobVehicle::count());
        $this->put("/jobs/{$second->id}/assignment", [...$form, 'accept' => array_column($strong, 'key'), 'reason' => 'Evening trip'])->assertSessionHasNoErrors();
        $this->assertSame(2, AcceptedWarning::count());
        $this->assertGreaterThan(0, AuditLog::where('action', 'accepted a warning')->count());
        // Both jobs show the same answer, and saving again does not ask again.
        $this->get("/jobs/{$first->id}")->assertInertia(fn ($p) => $p->where('extras.Assignment.warnings.0.reason', 'Evening trip'));
        $this->put("/jobs/{$second->id}/assignment", $this->form($second, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id, 'from_date' => '2027-03-08', 'to_date' => '2027-03-10']]))->assertSessionHasNoErrors();
        // One more shared day is a new question.
        $this->put("/jobs/{$second->id}/assignment", $this->form($second, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id, 'from_date' => '2027-03-07', 'to_date' => '2027-03-10']]))->assertSessionHasErrors('warnings');
    }

    public function test_cancelled_delivered_and_late_jobs(): void
    {
        $truck = $this->truck();
        $old = $this->job(null, ['loading_date' => today()->subDays(6), 'delivery_date' => today()->subDays(2), 'status' => 'in_transit']);
        JobVehicle::create(['move_id' => $old->id, 'vehicle_id' => $truck->id, 'from_date' => today()->subDays(6), 'to_date' => today()->subDays(2)]);
        $new = $this->job(null, ['loading_date' => today(), 'delivery_date' => today()->addDay()]);
        $row = [['vehicle_id' => $truck->id, 'driver_id' => null, 'from_date' => today()->toDateString(), 'to_date' => today()->addDay()->toDateString()]];
        $text = fn () => implode(' ', array_column(Assignments::warnings($new, $row, []), 'text'));
        $this->assertStringContainsString('still out', $text());
        $old->update(['status' => 'delivered', 'delivered_at' => now()->subDay()]);
        $this->assertSame('', $text());
        $old->update(['status' => 'booked', 'delivered_at' => null]);
        JobVehicle::query()->update(['to_date' => today()->addDays(3)]);
        $this->assertStringContainsString('is also on job', $text());
        $old->update(['status' => 'cancelled']);
        $this->assertSame('', $text());
    }

    public function test_capacity_papers_licence_and_dates_give_warnings(): void
    {
        $job = $this->job();
        Survey::create(['lead_id' => $job->lead_id, 'status' => 'done', 'total_cft' => 900]);
        $truck = $this->truck();
        VehicleDocument::create(['vehicle_id' => $truck->id, 'kind' => 'insurance', 'expires_on' => '2027-03-07']);
        VehicleDocument::create(['vehicle_id' => $truck->id, 'kind' => 'puc', 'expires_on' => '2027-03-08']);
        $driver = $this->worker('Mohan', 'driver', ['licence_expires_on' => '2027-03-06']);
        $rows = $this->form($job, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id, 'to_date' => '2027-03-09']]);
        $kinds = collect($this->postJson("/jobs/{$job->id}/assignment/check", $rows)->json('warnings'));
        $this->assertSame(['paper', 'paper', 'paper', 'capacity', 'dates'], $kinds->pluck('kind')->all());
        $this->assertStringContainsString('900 CFT, but this vehicle holds 600', $kinds->firstWhere('kind', 'capacity')['text']);
        $this->assertFalse($kinds->firstWhere('kind', 'dates')['strong']);
        // Two trucks have enough room together.
        $two = $this->form($job, [['vehicle_id' => $truck->id], ['vehicle_id' => $this->truck('HR55AB9999')->id]]);
        $this->assertNotContains('capacity', array_column($this->postJson("/jobs/{$job->id}/assignment/check", $two)->json('warnings'), 'kind'));
    }

    public function test_an_old_screen_cannot_overwrite_a_newer_assignment(): void
    {
        $job = $this->job();
        $form = $this->form($job, [['vehicle_id' => $this->truck()->id]]);
        $this->put("/jobs/{$job->id}/assignment", $form)->assertSessionHasNoErrors();
        $this->put("/jobs/{$job->id}/assignment", [...$form, 'vehicles' => []])->assertSessionHasErrors('version');
        $this->assertSame(1, JobVehicle::count());
    }

    public function test_the_same_person_twice_or_a_driver_without_licence_is_refused(): void
    {
        [$job, $truck, $driver, $packer] = [$this->job(), $this->truck(), $this->worker('Mohan', 'driver'), $this->worker('Suresh')];
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id, 'driver_id' => $driver->id]], [['worker_id' => $driver->id]]))->assertSessionHasErrors('crew');
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id, 'driver_id' => $packer->id]]))->assertSessionHasErrors('vehicles.0.driver_id');
        $truck->update(['active' => false]);
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id]]))->assertSessionHasErrors('vehicles.0.vehicle_id');
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id, 'from_date' => '2027-03-09']]))->assertSessionHasErrors('vehicles.0.to_date');
    }

    public function test_hire_amount_becomes_a_vendor_cost_that_sales_cannot_see(): void
    {
        $vendor = Vendor::create(['name' => 'Fast Carriers', 'kind' => 'transporter']);
        $job = $this->job();
        $truck = $this->truck('RJ14GC0001', ['ownership' => 'hired', 'vendor_id' => $vendor->id]);
        $row = ['vehicle_id' => $truck->id, 'driver_name' => 'Outside driver', 'driver_phone' => '9000000088', 'vendor_id' => $vendor->id, 'hire_paise' => 4000000];
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [[...$row, 'vendor_id' => null]]))->assertSessionHasErrors('vehicles.0.vendor_id');
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [$row]))->assertSessionHasNoErrors();
        $this->assertSame('Outside driver', $job->fresh()->driver_name);
        $charge = VendorCharge::sole();
        $this->assertSame([4000000, $job->id], [$charge->amount_paise, $charge->move_id]);
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [[...$row, 'hire_paise' => 4500000]]))->assertSessionHasNoErrors();
        $this->assertSame(4500000, VendorCharge::sole()->amount_paise);
        $slip = '/job-vehicles/'.JobVehicle::sole()->id.'/hire-slip/pdf';
        $this->get($slip)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/jobs/{$job->id}/loading-slip/pdf")->assertOk();

        $this->on($this->sales);
        $this->get($slip)->assertForbidden();
        $this->get("/jobs/{$job->id}/loading-slip/pdf")->assertOk();
        foreach ([$this->get("/jobs/{$job->id}"), $this->get("/jobs/{$job->id}/assignment")] as $page) {
            $this->assertStringNotContainsString('hire_paise', $page->getContent());
            $this->assertStringNotContainsString('Fast Carriers', $page->getContent());
            $this->assertStringNotContainsString('day_rate', $page->getContent());
        }
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, []))->assertForbidden();
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id, 'hire_paise' => 1]]))->assertSessionHasNoErrors();
        $this->assertSame(4500000, VendorCharge::sole()->amount_paise);

        $this->on($this->admin)->put("/jobs/{$job->id}/assignment", $this->form($job, []))->assertSessionHasNoErrors();
        $this->assertNotNull(VendorCharge::sole()->voided_at);
    }

    public function test_companies_and_sales_people_stay_apart(): void
    {
        [$job, $truck, $worker] = [$this->job(), $this->truck(), $this->worker('Mohan', 'driver')];
        $vendor = Vendor::create(['name' => 'Fast Carriers', 'kind' => 'transporter']);
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id, 'driver_id' => $worker->id]]))->assertSessionHasNoErrors();
        $form = $this->form($job, []);

        $this->on($this->user('sales', 'second@first.test'));
        $this->get("/jobs/{$job->id}/assignment")->assertForbidden();
        $this->put("/jobs/{$job->id}/assignment", $form)->assertForbidden();
        $this->post("/jobs/{$job->id}/condition", ['kind' => 'car', 'model' => 'X'])->assertForbidden();
        // The board says "busy" without telling whose customer it is.
        $this->get('/dispatch?date=2027-03-05')->assertOk()->assertInertia(fn ($p) => $p->has('bookings', 1)->where('bookings.0.job', null));
        foreach (['/vehicles', '/workers', '/vendors', "/vendors/{$vendor->id}", '/materials', '/expenses', '/profit'] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach (['/vehicles', '/workers', '/vendors', "/vendors/{$vendor->id}/payments"] as $url) {
            $this->post($url, [])->assertForbidden();
        }

        $this->on($this->company('Second Movers', 'admin@second.test'));
        $mine = $this->job($this->lead(['owner_id' => auth()->id()]));
        $this->put("/vehicles/{$truck->id}", [])->assertNotFound();
        $this->get("/vendors/{$vendor->id}")->assertNotFound();
        $this->get("/jobs/{$job->id}/assignment")->assertNotFound();
        $this->put("/jobs/{$mine->id}/assignment", $this->form($mine, [['vehicle_id' => $truck->id, 'driver_id' => $worker->id]]))->assertSessionHasErrors(['vehicles.0.vehicle_id', 'vehicles.0.driver_id']);
        $this->get('/dispatch?date=2027-03-05')->assertInertia(fn ($p) => $p->has('bookings', 0)->has('rows', 0));
        // The same number plate may be hired by both companies.
        $this->post('/vehicles', ['number' => 'hr 55 ab-1234', 'ownership' => 'own', 'type' => 'Truck'])->assertSessionHasNoErrors();
        $this->assertSame('HR55AB1234', Vehicle::sole()->number);
    }

    public function test_dispatch_board_shows_busy_free_and_open_jobs(): void
    {
        [$job, $open] = [$this->job(), $this->job()];
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $this->truck()->id]]))->assertSessionHasNoErrors();
        $this->truck('HR55FREE01');
        $this->worker('Suresh');
        $this->get('/dispatch?date=2027-03-05')->assertInertia(fn ($p) => $p->component('Operations/Dispatch', false)->where('from', '2027-03-01')->has('rows', 2)->has('bookings', 1)->has('open', 2)->where('open.1.id', $open->id)->where('open.1.missing', ['vehicle', 'driver', 'crew']));
        $this->get('/dispatch?view=day&by=worker&date=2027-03-05')->assertInertia(fn ($p) => $p->has('rows', 1)->has('bookings', 0));
    }

    public function test_vehicle_papers_are_private_and_reminders_come_once(): void
    {
        Storage::fake('local');
        $truck = $this->truck();
        $this->post("/vehicles/{$truck->id}/documents/insurance", ['number' => 'P1', 'expires_on' => today()->addDays(20)->toDateString(), 'file' => UploadedFile::fake()->image('paper.jpg', 800, 600)])->assertSessionHasNoErrors();
        $this->post("/vehicles/{$truck->id}/documents/puc", ['file' => UploadedFile::fake()->createWithContent('x.jpg', '<?php')])->assertSessionHasErrors('files');
        $this->get("/vehicles/{$truck->id}/documents/insurance")->assertOk();
        $this->assertStringNotContainsString('companies/', $this->get('/vehicles')->assertOk()->getContent());
        $this->on($this->sales)->get("/vehicles/{$truck->id}/documents/insurance")->assertForbidden();

        $this->worker('Mohan', 'driver', ['licence_expires_on' => today()->subDay()]);
        $this->assertSame(2, OperationsReminders::run());
        $this->assertSame(0, OperationsReminders::run());
        $this->assertSame($this->admin->id, Task::latest('id')->first()->assignee_id);
        $this->travel(14)->days();
        $this->assertSame(1, OperationsReminders::run());
        $this->travelBack();
    }

    public function test_vendor_bank_details_are_encrypted_and_not_in_the_log(): void
    {
        $this->post('/vendors', ['name' => 'Fast Carriers', 'kind' => 'transporter', 'bank' => ['account' => '000111222333', 'ifsc' => 'TEST0000001']])->assertSessionHasNoErrors();
        $vendor = Vendor::sole();
        $this->assertStringNotContainsString('000111222333', DB::table('vendors')->value('bank_details'));
        $this->assertStringContainsString('000111222333', Crypt::decryptString(DB::table('vendors')->value('bank_details')));
        $this->put("/vendors/{$vendor->id}", ['name' => 'Fast Carriers', 'kind' => 'transporter', 'bank' => ['account' => '000111222444']])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('000111222', json_encode(AuditLog::all()));
        $this->assertStringNotContainsString('000111222', $this->get('/vendors')->getContent());
        $this->get("/vendors/{$vendor->id}")->assertInertia(fn ($p) => $p->where('vendor.bank.account', '000111222444'));
    }

    public function test_condition_report_from_pickup_to_delivery(): void
    {
        Storage::fake('local');
        $job = $this->job();
        $this->on($this->sales)->post("/jobs/{$job->id}/condition", ['kind' => 'car', 'model' => 'Test hatchback', 'reg_number' => 'hr 26 z 0001'])->assertRedirect();
        $report = ConditionReport::sole();
        $this->assertSame('HR26Z0001', $report->reg_number);
        $checks = array_map(fn () => 'ok', ConditionReport::CHECKLIST['car']);
        $form = ['checks' => [...$checks, 'roof' => 'scratch'], 'odometer' => 42000, 'fuel' => 'half', 'damage' => 'Line on the roof', 'person' => 'Asha'];
        $this->put("/condition/{$report->id}/delivery", $form)->assertSessionHasErrors('checks');
        $this->put("/condition/{$report->id}/pickup", [...$form, 'checks' => ['roof' => 'ok']])->assertSessionHasErrors();
        $this->put("/condition/{$report->id}/pickup", $form)->assertSessionHasNoErrors();
        $this->post("/condition/{$report->id}/pickup/photos", ['files' => [UploadedFile::fake()->image('a.jpg', 3000, 2000)]])->assertSessionHasNoErrors();
        $this->put("/condition/{$report->id}/delivery", [...$form, 'odometer' => 41000])->assertSessionHasErrors('odometer');
        $this->put("/condition/{$report->id}/delivery", ['checks' => [...$checks, 'roof' => 'scratch', 'bonnet' => 'dent']] + ['odometer' => 42010] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['bonnet'], $report->fresh()->newDamage());
        $this->put("/condition/{$report->id}/pickup", $form)->assertForbidden();
        $photo = $report->photos()->first();
        $this->delete("/condition-photos/{$photo->id}")->assertForbidden();
        $this->get("/condition-photos/{$photo->id}")->assertOk();
        $this->get("/condition/{$report->id}")->assertInertia(fn ($p) => $p->where('worse', ['bonnet'])->where('locked', true));
        $this->get("/condition/{$report->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->delete("/condition/{$report->id}")->assertForbidden();
        $this->on($this->user('sales', 'second@first.test'));
        foreach (["/condition/{$report->id}", "/condition/{$report->id}/pdf", "/condition-photos/{$photo->id}"] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->on($this->admin)->delete("/condition/{$report->id}")->assertRedirect("/jobs/{$job->id}");
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_used_records_are_switched_off_not_deleted(): void
    {
        [$job, $truck, $worker] = [$this->job(), $this->truck(), $this->worker('Suresh')];
        $this->put("/jobs/{$job->id}/assignment", $this->form($job, [['vehicle_id' => $truck->id]], [['worker_id' => $worker->id]]))->assertSessionHasNoErrors();
        $this->delete("/vehicles/{$truck->id}")->assertStatus(409);
        $this->delete("/workers/{$worker->id}")->assertStatus(409);
        $this->delete('/vehicles/'.$this->truck('HR55AB0002')->id)->assertSessionHasNoErrors();
        foreach (['/vehicles', '/vehicles?show=papers&q=hr55', '/vehicles?show=off', '/workers', '/workers?role=driver&show=licence', '/vendors', '/vendors?show=due', '/dispatch', '/dispatch?view=day', '/materials', '/materials?show=low', '/expenses', '/profit', "/jobs/{$job->id}"] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_phone_numbers_of_people_and_vendors_need_ten_digits(): void
    {
        $worker = ['name' => 'Suresh', 'role' => 'driver', 'day_rate_paise' => 0];
        $this->post('/workers', [...$worker, 'phone' => '12345'])->assertSessionHasErrors(['phone' => 'Enter a phone number with at least 10 digits.']);
        $this->post('/workers', [...$worker, 'phone' => '+91 98100 00001'])->assertSessionHasNoErrors();
        $this->post('/vendors', ['name' => 'Fast', 'kind' => 'transporter', 'phone' => '12345'])->assertSessionHasErrors('phone');
        $job = $this->job();
        $this->put("/jobs/{$job->id}", ['driver_phone' => '12345'])->assertSessionHasErrors('driver_phone');
        // An old short number that comes back unchanged does not block the rest of the plan.
        $job->update(['driver_phone' => '12345']);
        $this->put("/jobs/{$job->id}", ['driver_phone' => '12345', 'instructions' => 'Call first'])->assertSessionHasNoErrors();
        $this->assertSame('Call first', $job->fresh()->instructions);
    }

    public function test_only_a_manager_opens_a_cancelled_job_again(): void
    {
        $job = $this->job();
        $job->lead->update(['owner_id' => $this->sales->id]);
        $this->post("/jobs/{$job->id}/status", ['status' => 'cancelled']);
        $this->on($this->sales)->post("/jobs/{$job->id}/status", ['status' => 'booked'])->assertForbidden();
        $this->assertSame('cancelled', $job->fresh()->status);
        $this->on($this->admin)->post("/jobs/{$job->id}/status", ['status' => 'booked'])->assertSessionHasNoErrors();
        $this->assertSame('booked', $job->fresh()->status);
    }
}
