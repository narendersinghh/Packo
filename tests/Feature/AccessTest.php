<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccessTest extends TestCase
{
    public function test_guests_are_sent_to_sign_in(): void
    {
        auth()->logout();
        foreach (['/', '/leads', '/invoices', '/settings', '/team', '/logs', '/logs/errors', '/connections', '/reports'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    public function test_one_company_cannot_open_or_change_another_companys_records(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document())->assertSessionHasNoErrors();
        $quotation = $lead->quotations()->first();
        $other = $this->company('Second Movers', 'admin@second.test');
        $this->on($other);

        $this->get("/leads/{$lead->id}")->assertNotFound();
        $this->put("/leads/{$lead->id}", ['name' => 'X', 'phone' => '9000000009'])->assertNotFound();
        $this->get("/quotations/{$quotation->id}/pdf")->assertNotFound();
        $this->put("/team/{$this->sales->id}", [])->assertNotFound();
        $this->get('/leads')->assertInertia(fn ($p) => $p->where('leads.total', 0));
        $this->getJson('/leads/search?q=Asha')->assertExactJson([]);
        // Ids from the first company are refused inside forms too.
        $this->post('/leads', ['name' => 'Test', 'phone' => '9000000010', 'owner_id' => $this->sales->id])->assertSessionHasErrors('owner_id');
        $this->post('/tasks', ['title' => 'T', 'type' => 'Call', 'priority' => 'low', 'due_at' => now()->addDay(), 'lead_id' => $lead->id])->assertSessionHasErrors('lead_id');
    }

    public function test_without_a_company_nothing_is_returned(): void
    {
        $this->lead();
        app(Tenant::class)->set(null);
        $this->assertSame(0, Lead::count());
    }

    public function test_sales_staff_only_reach_their_own_leads(): void
    {
        $mine = $this->lead();
        $theirs = $this->lead(['phone' => '9000000002', 'name' => 'Other', 'owner_id' => $this->admin->id]);
        $this->on($this->sales);
        $this->get("/leads/{$mine->id}")->assertOk();
        foreach (["/leads/{$theirs->id}", '/team', '/settings', '/logs', '/logs/errors', '/connections', '/leads/export'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post("/leads/{$theirs->id}/note", ['body' => 'x'])->assertForbidden();
        $this->post("/leads/{$theirs->id}/payments", ['kind' => 'receipt', 'amount_paise' => 1000, 'mode' => 'cash', 'received_on' => today()->toDateString()])->assertForbidden();
        $this->post("/leads/{$mine->id}/owner", ['owner_id' => $this->admin->id])->assertForbidden();
        $this->delete("/leads/{$mine->id}")->assertForbidden();
        $this->get('/leads')->assertInertia(fn ($p) => $p->where('leads.total', 1));
        // The duplicate warning must not reveal whose lead it is.
        $this->getJson('/leads/duplicate?phone=9000000002')->assertJson(['id' => null, 'name' => null]);
    }

    public function test_managers_must_set_up_two_step_login(): void
    {
        $this->admin->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->on($this->admin->fresh())->get('/leads')->assertRedirect('/security');
        $this->get('/security')->assertOk();
    }

    public function test_sign_in_rejects_switched_off_accounts_and_slows_guessing(): void
    {
        auth()->logout();
        $this->sales->forceFill(['active' => false, 'two_factor_confirmed_at' => null])->save();
        $this->post('/login', ['email' => 'sales@first.test', 'password' => 'correct-horse-12'])->assertSessionHasErrors();
        $this->assertGuest();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'admin@first.test', 'password' => 'wrong']);
        }
        $this->post('/login', ['email' => 'admin@first.test', 'password' => 'wrong'])->assertStatus(429);
        app(Tenant::class)->set($this->admin->company);
        $this->assertGreaterThan(0, AuditLog::where('action', 'sign-in failed')->count());
    }

    public function test_right_password_still_needs_the_second_step(): void
    {
        auth()->logout();
        $this->admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();
        $this->post('/login', ['email' => 'admin@first.test', 'password' => 'correct-horse-12'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
    }

    public function test_a_switched_off_user_is_signed_out_at_once(): void
    {
        $this->on($this->sales)->get('/leads')->assertOk();
        $this->sales->forceFill(['active' => false])->save();
        $this->get('/leads')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_the_only_admin_cannot_be_removed(): void
    {
        $this->put("/team/{$this->admin->id}", ['name' => 'A', 'email' => 'admin@first.test', 'role' => 'sales'])->assertStatus(409);
        $this->assertSame('admin', $this->admin->fresh()->role);
    }

    public function test_switching_off_a_person_hands_over_open_work(): void
    {
        $lead = $this->lead();
        $other = $this->user('sales', 'other@first.test');
        $this->post("/team/{$this->sales->id}/deactivate", ['to' => [$other->id]])->assertSessionHasNoErrors();
        $this->assertSame($other->id, $lead->fresh()->owner_id);
        $this->assertFalse(User::find($this->sales->id)->active);
    }

    public function test_security_headers_are_sent(): void
    {
        $r = $this->get('/leads');
        $this->assertStringContainsString("frame-ancestors 'none'", $r->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('unsafe-inline', $r->headers->get('Content-Security-Policy'));
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_uploads_accept_only_real_pictures_and_pdfs(): void
    {
        Storage::fake('local');
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/files", ['files' => [UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo 1;')]])->assertSessionHasErrors();
        $this->post("/leads/{$lead->id}/files", ['files' => [UploadedFile::fake()->createWithContent('notes.txt', 'Hello')]])->assertSessionHasErrors(['files.0' => 'Only photos (JPG, PNG or WebP) and PDF files can be added.']);
        $this->post("/leads/{$lead->id}/files", ['files' => [UploadedFile::fake()->image('room.png', 3000, 1000)]])->assertSessionHasNoErrors();
        $file = $lead->attachments()->first();
        $this->assertSame(2000, getimagesizefromstring(Storage::disk('local')->get($file->path))[0]);
        $this->get("/files/{$file->id}")->assertOk();
        $this->on($this->user('sales', 'x@first.test'))->get("/files/{$file->id}")->assertForbidden();
    }

    public function test_every_screen_opens(): void
    {
        $lead = $this->lead();
        foreach (['/', '/?period=year', '/leads', '/leads?view=board', '/leads?q=900&follow=today&sort=value', "/leads/{$lead->id}", '/tasks', '/tasks?who=team&show=done', '/calendar', '/quotations', "/leads/{$lead->id}/quotations/new",
            '/jobs', '/invoices', '/invoices?status=overdue', '/payments', '/reports', '/reports?tab=calls', '/reports?tab=money', '/team', '/settings', '/logs', '/logs/errors', '/connections', '/security', '/leads/export'] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
