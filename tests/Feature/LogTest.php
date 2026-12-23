<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Services\Errors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class LogTest extends TestCase
{
    private function breaking(callable $action, string $path = 'boom'): void
    {
        config(['app.debug' => false]);
        Route::middleware(['web', 'auth'])->any($path, $action);
    }

    public function test_activity_shows_who_did_and_opened_what(): void
    {
        $lead = $this->lead();
        $this->on($this->sales);
        $this->get("/leads/{$lead->id}")->assertOk();
        $this->get("/leads/{$lead->id}")->assertOk();
        $this->post("/leads/{$lead->id}/note", ['body' => 'Asked for a lift'])->assertSessionHasNoErrors();
        $this->post('/tasks', ['title' => 'Send boxes', 'type' => 'other', 'lead_id' => $lead->id, 'due_at' => now()->addDay()->toDateTimeString()]);
        $mine = AuditLog::where('user_id', $this->sales->id);
        $this->assertSame(1, (clone $mine)->where('action', 'opened')->count(), 'Opening it twice in a row is one visit.');
        $this->assertSame('Asha Nair', (clone $mine)->where('action', 'added a note')->value('summary') ?: null);

        $this->on($this->admin)->get("/logs?user={$this->sales->id}&type=opened")->assertInertia(fn (Page $p) => $p->component('Logs', false)->where('tab', 'activity')->has('entries.data', 1)->where('entries.data.0.user.name', 'Sales'));
        $this->get('/logs?type=changes&from='.today()->toDateString().'&to='.today()->toDateString())->assertInertia(fn (Page $p) => $p->where('entries.data', fn ($rows) => collect($rows)->contains('action', 'added a note') && ! collect($rows)->contains('action', 'opened')));
        $this->get('/logs?to='.today()->subDay()->toDateString())->assertInertia(fn (Page $p) => $p->has('entries.data', 0));
        $this->get('/audit')->assertRedirect('/logs');
    }

    public function test_an_error_is_recorded_once_counted_solved_and_comes_back(): void
    {
        $this->breaking(fn () => throw new \RuntimeException('Truck 12 has no driver'));
        $this->on($this->sales)->get('/boom')->assertStatus(500)->assertSee('It has been recorded');
        $this->get('/boom')->assertStatus(500);
        $error = ErrorLog::sole();
        $this->assertSame(['code', 2, 'GET /boom', $this->sales->id], [$error->kind, $error->times, $error->page, $error->user_id]);
        $this->assertStringStartsWith('tests/Feature/LogTest.php:', $error->location);

        $this->on($this->admin)->get('/logs/errors')->assertInertia(fn (Page $p) => $p->where('openErrors', 1)->where('counts.code', 1)->where('entries.data.0.user.name', 'Sales'));
        $this->post("/logs/errors/{$error->id}", ['solved' => true])->assertSessionHas('success');
        $this->get('/logs/errors')->assertInertia(fn (Page $p) => $p->where('openErrors', 0)->has('entries.data', 0));
        $this->get('/logs/errors?show=solved')->assertInertia(fn (Page $p) => $p->has('entries.data', 1));
        $this->get('/boom');
        $this->assertTrue($error->fresh()->came_back);
        $this->assertNull($error->fresh()->solved_at);
    }

    public function test_customer_details_are_left_out(): void
    {
        $this->breaking(fn () => DB::table('leads')->where('missing_column', 'Asha Nair 9876543210')->get(), 'one');
        $this->breaking(fn () => DB::table('users')->insert(['company_id' => $this->admin->company_id, 'name' => 'X', 'email' => 'admin@first.test', 'password' => 'top-secret', 'role' => 'sales']), 'two');
        $this->breaking(fn () => throw new \RuntimeException('Cannot call +91 98765 43210 or asha.nair@example.com with '.str_repeat('aB3', 16)), 'x/'.str_repeat('Zz9', 16));
        foreach (['one', 'two', 'x/'.str_repeat('Zz9', 16)] as $path) {
            $this->get('/'.$path)->assertStatus(500);
        }
        $this->assertEqualsCanonicalizing(['conflict', 'database', 'code'], ErrorLog::pluck('kind')->all());
        $all = ErrorLog::all()->makeVisible('fingerprint')->toJson(JSON_UNESCAPED_SLASHES);
        foreach (['Asha', '98765', 'admin@first', 'asha.nair', 'top-secret', 'aB3aB3', 'Zz9Zz9', base_path()] as $private) {
            $this->assertStringNotContainsString($private, $all);
        }
        $this->assertStringContainsString("Unknown column 'missing_column'", $all);
        $this->assertStringContainsString('users_email_unique', $all);
    }

    public function test_errors_from_the_browser(): void
    {
        $this->on($this->sales)->postJson('/errors', ['type' => 'TypeError', 'message' => 'x is not a function', 'stack' => 'TypeError: x is not a function at Show ('.url('/build/assets/Show-Ab12Cd34.js').':3:210)', 'page' => '/leads/5'])->assertNoContent();
        $this->postJson('/errors', ['type' => 'TypeError', 'message' => 'Failed to fetch dynamically imported module: /build/assets/Show-Ab12Cd34.js', 'page' => '/leads'])->assertNoContent();
        $error = ErrorLog::where('kind', 'browser')->sole();
        $this->assertSame(['Show (3:210)', '/leads/5'], [$error->location, $error->page]);
        $this->assertSame(1, ErrorLog::where('kind', 'conflict')->count());
        $this->postJson('/errors', ['message' => ''])->assertUnprocessable();
        auth()->logout();
        $this->postJson('/errors', ['type' => 'E', 'message' => 'm', 'page' => '/'])->assertUnauthorized();
    }

    public function test_each_company_sees_only_its_own_errors_and_only_admins_do(): void
    {
        app(\App\Support\Tenant::class)->set(null);
        Errors::capture(new \RuntimeException('Before anyone signed in'));
        $this->on($this->admin);
        Errors::capture(new \RuntimeException('Ours'));
        $this->get('/logs/errors')->assertInertia(fn (Page $p) => $p->has('entries.data', 2));

        $other = $this->company('Second Movers', 'admin@second.test');
        $this->on($other)->get('/logs/errors')->assertInertia(fn (Page $p) => $p->has('entries.data', 0));
        $this->post('/logs/errors/'.ErrorLog::where('message', 'Ours')->value('id'), ['solved' => true])->assertNotFound();
        $this->on($this->sales)->get('/logs/errors')->assertForbidden();
        $this->get('/logs')->assertForbidden();
    }

    public function test_inside_the_app_a_broken_page_keeps_the_menu(): void
    {
        $this->breaking(fn () => throw new \RuntimeException('Broken'));
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())];
        $this->get('/boom', $headers)->assertStatus(500)->assertJsonPath('component', 'Problem')->assertJsonPath('props.status', 500);
        $this->from('/leads')->post('/boom', [], $headers)->assertRedirect('/leads')->assertSessionHas('error');
        $this->get('/leads/999999', $headers)->assertNotFound()->assertJsonPath('component', 'Problem');
        $this->assertSame(1, ErrorLog::count());
    }
}
