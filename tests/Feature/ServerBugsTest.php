<?php

namespace Tests\Feature;

use App\Jobs\CompanyJob;
use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Services\Errors;
use App\Support\Lookups;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Each test here is a bug that was found and fixed: signing in, logs, background work and server scripts. */
class ServerBugsTest extends TestCase
{
    private function inertia(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())];
    }

    public function test_plain_pages_open_as_whole_pages_from_inside_the_app(): void
    {
        $this->get('/user/confirm-password', $this->inertia())->assertStatus(409)->assertHeader('X-Inertia-Location', url('/user/confirm-password'));
        auth()->logout();
        $this->flushSession();
        // After signing out, or when the session has ended.
        $this->get('/leads', $this->inertia())->assertRedirect('/login');
        $this->get('/login', $this->inertia())->assertStatus(409)->assertHeader('X-Inertia-Location', url('/login'));
    }

    public function test_the_message_on_a_plain_page_is_not_lost(): void
    {
        $this->sales->forceFill(['active' => false])->save();
        $this->on($this->sales->fresh());
        $this->get('/leads', $this->inertia())->assertRedirect('/login');
        $this->get('/login', $this->inertia())->assertStatus(409);
        $this->get('/login')->assertOk()->assertSee('This account is switched off');
    }

    public function test_a_refused_action_keeps_the_form_open(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $quote = $lead->quotations()->first();
        $this->post("/quotations/{$quote->id}/link");
        // Inertia closes a form only when no errors come back.
        $this->from("/quotations/{$quote->id}")->put("/quotations/{$quote->id}", $this->document(), $this->inertia())
            ->assertRedirect("/quotations/{$quote->id}")->assertSessionHas('error')->assertSessionHasErrors();
    }

    public function test_password_help_does_not_show_which_emails_have_an_account(): void
    {
        Notification::fake();
        auth()->logout();
        $known = $this->post('/forgot-password', ['email' => 'sales@first.test'])->getSession()->all();
        $this->flushSession();
        $unknown = $this->post('/forgot-password', ['email' => 'nobody@first.test'])->assertSessionHasNoErrors()->getSession()->all();
        $this->assertSame($known['status'], $unknown['status']);
        $this->flushSession();
        $try = fn ($email) => $this->post('/reset-password', ['token' => 'x', 'email' => $email, 'password' => 'correct-horse-13', 'password_confirmation' => 'correct-horse-13'])->assertSessionHasErrors('email')->getSession()->get('errors');
        $this->assertEquals($try('sales@first.test'), $try('nobody@first.test'));
    }

    public function test_changed_bank_details_are_in_the_log_without_the_numbers(): void
    {
        $form = ['name' => 'First Movers', 'state_code' => '06', 'gstin' => '06AAAAA0000A1Z5', 'address' => 'Gurugram'];
        $this->post('/settings/company', [...$form, 'bank' => ['account' => '111122223333']])->assertSessionHasNoErrors();
        $count = AuditLog::where('subject_type', 'Company')->where('changes', 'like', '%bank_details%')->count();
        $this->assertSame(1, $count);
        $this->post('/settings/company', [...$form, 'bank' => ['account' => '999988887777']]);
        $this->assertSame(2, AuditLog::where('changes', 'like', '%bank_details%')->count());
        $this->post('/settings/company', [...$form, 'bank' => ['account' => '999988887777']]);
        $this->assertSame(2, AuditLog::where('changes', 'like', '%bank_details%')->count(), 'Saved again without a change.');
        $this->assertStringNotContainsString('99998888', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_numbers_at_the_end_of_a_sentence_are_hidden_in_the_error_log(): void
    {
        Errors::capture(new \RuntimeException('Could not send to 9876543210. Tried 98765 43211, tel.9876543212.'));
        Errors::capture(new \RuntimeException('Bad call to hooks/test-service/'.str_repeat('abcdEFGH', 6)));
        $all = ErrorLog::all()->toJson();
        foreach (['98765', '43211', 'abcdEFGH'] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
        Errors::capture(new \RuntimeException('Took 1234567890.123456 ms'));
        $this->assertStringContainsString('1234567890.123456', ErrorLog::latest('id')->value('message'));
    }

    public function test_an_error_in_background_work_belongs_to_its_company(): void
    {
        BrokenJob::$company = $this->admin->company_id;
        $job = new BrokenJob;
        app(\App\Support\Tenant::class)->set(null);
        try {
            $job->handle();
            $this->fail();
        } catch (\RuntimeException $e) {
            report($e);
        }
        $this->assertSame([[$this->admin->company_id, 1]], ErrorLog::get()->map(fn ($e) => [$e->company_id, $e->times])->all());
        $this->assertNull(app(\App\Support\Tenant::class)->id());
    }

    public function test_planned_work_never_starts_another_program(): void
    {
        // The server's settings do not allow PHP to start programs (deploy/php.ini), so such a command would never run.
        $this->artisan('schedule:list')->assertOk();
        foreach (app(Schedule::class)->events() as $event) {
            $this->assertInstanceOf(\Illuminate\Console\Scheduling\CallbackEvent::class, $event, (string) $event->command);
        }
        $this->assertNotEmpty(app(Schedule::class)->events());
    }

    public function test_work_is_not_started_again_while_it_is_still_running(): void
    {
        preg_match('/--timeout=(\d+)/', file_get_contents(base_path('deploy/systemd/packo-worker.service')), $m);
        $this->assertGreaterThan((int) $m[1], config('queue.connections.database.retry_after'));
    }

    public function test_lists_are_not_kept_from_before_a_change_was_saved(): void
    {
        DB::transaction(function () {
            \App\Models\Source::first()->update(['name' => 'Renamed']);
            // Someone else opens a page before this is saved, and the old list is kept again.
            Cache::put("lookups:{$this->admin->company_id}", ['old'], 3600);
        });
        $this->assertContains('Renamed', array_column(Lookups::all()['sources'], 'name'));
    }

    public function test_server_scripts(): void
    {
        $read = fn ($file) => file_get_contents(base_path("deploy/{$file}"));
        // MySQL updates itself at night. "Requires" would stop Packo with it and never start it again.
        foreach (['web', 'worker', 'schedule'] as $unit) {
            $this->assertStringNotContainsString('Requires=', $read("systemd/packo-{$unit}.service"));
        }
        $this->assertStringContainsString('packo-schedule.timer', $read('deploy.sh'));
        $this->assertMatchesRegularExpression('/systemctl stop .*packo-worker/', $read('restore.sh'));
        $this->assertStringContainsString('set-timezone Asia/Kolkata', $read('setup.sh'));
        foreach (glob(base_path('deploy/*.sh')) as $script) {
            exec('bash -n '.escapeshellarg($script), $out, $code);
            $this->assertSame(0, $code, $script);
        }
    }
}

class BrokenJob extends CompanyJob
{
    public static int $company;

    protected function run(): void
    {
        throw new \RuntimeException('The service did not answer');
    }
}
