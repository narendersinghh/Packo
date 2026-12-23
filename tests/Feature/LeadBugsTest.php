<?php

namespace Tests\Feature;

use App\Models\CustomField;
use App\Models\Event;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Stage;
use App\Models\Survey;
use App\Models\Task;
use App\Services\Leads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Each test here is a bug that was found and fixed. */
class LeadBugsTest extends TestCase
{
    private function form(Lead $lead, array $more = []): array
    {
        return ['name' => $lead->name, 'phone' => $lead->phone, 'move_type' => 'home', ...$more];
    }

    public function test_a_phone_number_needs_ten_digits_not_ten_characters(): void
    {
        foreach (['98765 4321', '----------', '(98) 7654-32'] as $bad) {
            $this->post('/leads', ['name' => 'Short', 'phone' => $bad])->assertSessionHasErrors('phone');
        }
        $this->postJson('/leads/import', ['rows' => [['name' => 'Short', 'phone' => '98765 4321']]])->assertJson(['added' => 0]);
        foreach (['+91 98765 43210', '098765-43211', '0124 456 7890', '(022) 2345 6789'] as $good) {
            $this->post('/leads', ['name' => 'Fine', 'phone' => $good])->assertSessionHasNoErrors();
        }
        $this->assertSame(['9876543210', '9876543211', '1244567890', '2223456789'], Lead::orderBy('id')->pluck('phone_key')->all());
    }

    public function test_a_new_lead_cannot_go_to_a_switched_off_person(): void
    {
        $gone = $this->user('sales', 'gone@first.test', ['active' => false]);
        $this->post('/leads', ['name' => 'New', 'phone' => '9000000040', 'owner_id' => $gone->id])->assertSessionHasErrors('owner_id');
    }

    public function test_editing_a_lead_keeps_the_values_of_hidden_fields(): void
    {
        $shown = CustomField::create(['label' => 'Society', 'type' => 'text']);
        $hidden = CustomField::create(['label' => 'Gate pass', 'type' => 'text']);
        $lead = $this->lead(['custom' => [$shown->id => 'Green Park', $hidden->id => 'Needed']]);
        $hidden->update(['active' => false]);
        $this->put("/leads/{$lead->id}", $this->form($lead, ['custom' => [$shown->id => 'Blue Park']]))->assertSessionHasNoErrors();
        $this->assertEquals([$shown->id => 'Blue Park', $hidden->id => 'Needed'], $lead->fresh()->custom);
    }

    public function test_deleting_several_leads_ends_their_links_and_tasks(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $quote = $lead->quotations()->first();
        $path = parse_url($this->post("/quotations/{$quote->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $task = Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->sales->id, 'title' => 'Call', 'due_at' => now()]);
        Survey::create(['lead_id' => $lead->id, 'scheduled_at' => now()]);
        $this->post('/leads/bulk', ['ids' => [$lead->id], 'action' => 'delete']);
        $this->get($path)->assertNotFound();
        $this->assertSame('cancelled', $task->fresh()->status);
        // Nothing of it stays behind in lists, where opening it would fail.
        $this->get('/quotations')->assertInertia(fn ($p) => $p->where('quotations.total', 0));
        $this->get('/calendar')->assertInertia(fn ($p) => $p->where('items', fn ($items) => collect($items)->where('kind', 'survey')->isEmpty()));
        $this->get('/')->assertInertia(fn ($p) => $p->where('activity', []));
    }

    public function test_finished_leads_are_not_late(): void
    {
        $open = $this->lead(['next_follow_up_at' => now()->subHour()]);
        $lost = $this->lead(['phone' => '9000000041', 'next_follow_up_at' => now()->subHour()]);
        Leads::moveTo($lost, Leads::stage('lost'), LostReason::first()->id);
        $this->get('/')->assertInertia(fn ($p) => $p->where('stats.overdue_follow', 1));
        foreach (['overdue', 'today', 'week'] as $follow) {
            $this->travelTo(today()->setTime(12, 0));
            Lead::query()->update(['next_follow_up_at' => $follow === 'overdue' ? now()->subHour() : now()->addHour()]);
            $this->get("/leads?follow={$follow}")->assertInertia(fn ($p) => $p->where('leads.total', 1)->where('leads.data.0.id', $open->id));
        }
    }

    public function test_the_closing_date_stays_when_a_lead_moves_between_finished_stages(): void
    {
        $lead = $this->lead();
        $second = Stage::create(['name' => 'Feedback taken', 'kind' => 'won', 'position' => 9]);
        Leads::moveTo($lead, Leads::stage('won'));
        $closed = $lead->fresh()->closed_at;
        $this->travel(40)->days();
        $this->post("/leads/{$lead->id}/stage", ['stage_id' => $second->id])->assertSessionHasNoErrors();
        $this->assertTrue($closed->equalTo($lead->fresh()->closed_at));
        // Won and then lost is a new ending.
        $this->post("/leads/{$lead->id}/stage", ['stage_id' => Leads::stage('lost')->id, 'lost_reason_id' => LostReason::first()->id]);
        $this->assertTrue($lead->fresh()->closed_at->isToday());
    }

    public function test_several_leads_can_be_marked_lost_together(): void
    {
        $ids = [$this->lead()->id, $this->lead(['phone' => '9000000042'])->id];
        $reason = LostReason::first();
        $this->post('/leads/bulk', ['ids' => $ids, 'action' => 'stage', 'stage_id' => Leads::stage('lost')->id, 'lost_reason_id' => $reason->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, Lead::where('lost_reason_id', $reason->id)->count());
        $this->assertSame(2, DB::table('activities')->where('body', "Moved to Lost: {$reason->name}")->count());
    }

    public function test_an_open_lead_has_no_lost_reason(): void
    {
        $this->post('/leads', ['name' => 'New', 'phone' => '9000000043', 'lost_reason_id' => LostReason::first()->id])->assertSessionHasNoErrors();
        $this->assertNull(Lead::first()->lost_reason_id);
    }

    public function test_sheets_with_a_time_after_the_date_are_read_day_first(): void
    {
        $row = fn ($phone, $date) => ['name' => 'Someone', 'phone' => $phone, 'move_date' => $date];
        $this->postJson('/leads/import', ['rows' => [$row('9000000061', '05/01/2027 00:00'), $row('9000000062', '05-01-2027 10:30:00'), $row('9000000063', '05/01/2027, 4:30 PM')]])->assertJson(['added' => 3]);
        $this->assertSame(['2027-01-05'], Lead::get()->map(fn ($l) => $l->move_date?->format('Y-m-d'))->unique()->values()->all());
    }

    public function test_packos_own_export_can_be_imported_again(): void
    {
        $this->lead(['phone' => '+91 98765 43210']);
        $csv = $this->get('/leads/export')->streamedContent();
        $rows = array_map(fn ($l) => str_getcsv($l, escape: ''), array_filter(explode("\n", $csv)));
        $phone = $rows[1][2];
        Lead::query()->forceDelete();
        $this->postJson('/leads/import', ['rows' => [['name' => 'Asha', 'phone' => $phone]]])->assertJson(['added' => 1]);
        $this->assertSame('+91 98765 43210', Lead::first()->phone);
    }

    public function test_a_person_can_still_edit_work_that_was_given_to_them_on_someone_elses_lead(): void
    {
        $lead = $this->lead(['owner_id' => $this->admin->id]);
        $task = Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->sales->id, 'title' => 'Call', 'due_at' => now()]);
        $event = Event::create(['lead_id' => $lead->id, 'user_id' => $this->sales->id, 'title' => 'Visit', 'starts_at' => now(), 'ends_at' => now()]);
        $other = $this->lead(['phone' => '9000000044', 'owner_id' => $this->admin->id]);
        $this->on($this->sales);
        $form = ['title' => 'Call again', 'type' => 'Call', 'priority' => 'low', 'due_at' => now()->addDay()->toDateTimeString(), 'lead_id' => $lead->id, 'assignee_id' => $this->sales->id];
        $this->put("/tasks/{$task->id}", $form)->assertRedirect();
        $this->assertSame('Call again', $task->fresh()->title);
        $this->put("/events/{$event->id}", ['title' => 'Visit 2', 'starts_at' => now(), 'ends_at' => now(), 'lead_id' => $lead->id])->assertRedirect();
        $this->put("/tasks/{$task->id}", [...$form, 'lead_id' => $other->id])->assertForbidden();
        $this->put("/tasks/{$task->id}", ['assignee_id' => null])->assertSessionHasErrors('assignee_id');
    }

    public function test_switching_a_person_off_hands_over_planned_surveys_and_old_ones_can_still_be_saved(): void
    {
        $lead = $this->lead();
        $planned = Survey::create(['lead_id' => $lead->id, 'surveyor_id' => $this->sales->id, 'scheduled_at' => now()->addDay()]);
        $done = Survey::create(['lead_id' => $lead->id, 'surveyor_id' => $this->sales->id, 'status' => 'done']);
        $b = $this->user('sales', 'b@first.test');
        $this->post("/team/{$this->sales->id}/deactivate", ['to' => [$b->id]])->assertSessionHasNoErrors();
        $this->assertSame($b->id, $planned->fresh()->surveyor_id);
        $form = ['mode' => 'visit', 'status' => 'done', 'surveyor_id' => $this->sales->id, 'items' => []];
        $this->put("/surveys/{$done->id}", $form)->assertSessionHasNoErrors();
        $this->put("/surveys/{$planned->id}", $form)->assertSessionHasErrors('surveyor_id');
    }

    public function test_the_surveyor_can_fill_in_a_survey_of_a_colleagues_lead(): void
    {
        $lead = $this->lead(['owner_id' => $this->admin->id, 'value_paise' => 777700]);
        $visitor = $this->user('sales', 'visitor@first.test');
        $survey = Survey::create(['lead_id' => $lead->id, 'surveyor_id' => $visitor->id]);
        $this->on($visitor)->get("/surveys/{$survey->id}")->assertOk()->assertSee($lead->name)->assertDontSee('777700');
        $this->put("/surveys/{$survey->id}", ['surveyor_id' => $visitor->id, 'mode' => 'visit', 'status' => 'done', 'items' => [['room' => 'Hall', 'name' => 'Sofa', 'qty' => 1, 'cft' => 40]]])->assertSessionHasNoErrors();
        $this->assertSame('done', $survey->fresh()->status);
        $this->delete("/surveys/{$survey->id}")->assertForbidden();
        $this->get("/leads/{$lead->id}")->assertForbidden();
        $this->on($this->user('sales', 'other3@first.test'))->get("/surveys/{$survey->id}")->assertForbidden();
    }

    public function test_one_bad_picture_does_not_leave_half_the_files_behind(): void
    {
        Storage::fake('local');
        $lead = $this->lead();
        // The start of a real picture, so the type check passes, but it cannot be opened.
        $broken = substr(UploadedFile::fake()->image('a.png', 50, 50)->getContent(), 0, 40);
        $this->post("/leads/{$lead->id}/files", ['files' => [UploadedFile::fake()->image('good.jpg', 50, 50), UploadedFile::fake()->createWithContent('broken.png', $broken)]])->assertSessionHasErrors('files');
        $this->assertSame(0, $lead->attachments()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_large_phone_photos_fit_in_memory(): void
    {
        // 50 megapixels, as many phones take, and turned on its side.
        $dir = sys_get_temp_dir().'/packo-photo-'.getmypid();
        @mkdir($dir);
        file_put_contents("{$dir}/run.php", <<<'CODE'
            <?php
            ini_set('memory_limit', '256M');
            chdir($argv[1]);
            require 'vendor/autoload.php';
            (require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $i = imagecreate(8160, 6120);
            imagecolorallocate($i, 9, 99, 99);
            imagejpeg($i, "{$argv[2]}/a.jpg", 10);
            unset($i);
            $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
            file_put_contents("{$argv[2]}/a.jpg", "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr(file_get_contents("{$argv[2]}/a.jpg"), 2));
            $size = getimagesizefromstring(App\Http\Controllers\AttachmentController::cleanImage(new Illuminate\Http\UploadedFile("{$argv[2]}/a.jpg", 'p.jpg', null, null, true)));
            echo "{$size[0]}x{$size[1]}";
            CODE);
        $php = basename(PHP_BINARY) === 'frankenphp' ? [PHP_BINARY, 'php-cli'] : [PHP_BINARY];
        exec(implode(' ', array_map('escapeshellarg', [...$php, "{$dir}/run.php", base_path(), $dir])).' 2>&1', $out);
        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
        $this->assertSame('1500x2000', implode("\n", $out));
    }

    public function test_deleting_a_stage_does_not_read_all_its_leads(): void
    {
        $from = Stage::create(['name' => 'Extra', 'kind' => 'open', 'position' => 8]);
        $this->lead(['stage_id' => $from->id]);
        $read = 0;
        Lead::retrieved(function () use (&$read) { $read++; });
        $this->delete("/settings/stages/{$from->id}")->assertStatus(409);
        $this->delete("/settings/stages/{$from->id}", ['move_to' => Stage::where('is_initial', true)->value('id')])->assertSessionHasNoErrors();
        $this->assertSame(0, $read);
        $this->assertSame('New enquiry', Lead::first()->stage->name);
    }
}
