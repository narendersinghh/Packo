<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Move;
use App\Models\Quotation;
use App\Models\Survey;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Opens every screen with a realistic amount of data, for every role. */
class ScreensTest extends TestCase
{
    public function test_every_screen_opens_for_every_role(): void
    {
        putenv('DEMO_PASSWORD=demo-password-1');
        $_ENV['DEMO_PASSWORD'] = $_SERVER['DEMO_PASSWORD'] = 'demo-password-1';
        $this->seed(DatabaseSeeder::class);

        foreach (['admin' => 'admin', 'manager' => 'ravi', 'sales' => 'neha'] as $role => $name) {
            $user = User::where('email', "{$name}@demo.example")->firstOrFail();
            $user->forceFill(['two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => now()])->saveQuietly();
            $this->on($user);
            $mine = fn ($q) => $user->seesAll() ? $q : $q->where('owner_id', $user->id);
            $lead = $mine(Lead::whereHas('moves'))->firstOrFail();
            $urls = ['/', '/?period=today', '/leads', '/leads?view=board', '/leads?sort=follow_up&follow=overdue', '/leads?q=9000', '/leads?sort=value&from=2020-01-01', '/tasks', '/tasks?show=late', '/calendar', '/quotations', '/quotations?status=expired',
                '/jobs', '/invoices', '/invoices?status=overdue', '/payments', '/reports', '/reports?tab=calls', '/reports?tab=money', '/security',
                "/leads/{$lead->id}", "/leads/{$lead->id}/quotations/new", '/quotations/'.Quotation::where('lead_id', $lead->id)->value('id'), '/jobs/'.Move::where('lead_id', $lead->id)->value('id'),
                '/surveys/'.Survey::where('lead_id', $lead->id)->value('id'), ...($user->can('manage') ? ['/leads/export'] : []), ...($role === 'admin' ? ['/team', '/settings', '/design', '/logs', '/logs/errors', '/connections'] : [])];
            foreach ($urls as $url) {
                $this->assertSame(200, $this->get($url)->getStatusCode(), "{$role} {$url}");
            }
            $this->openTheRest($user);
            if ($role !== 'admin') {
                foreach (['/team', '/settings', '/logs', '/logs/errors', '/connections'] as $url) {
                    $this->assertSame(403, $this->get($url)->getStatusCode(), "{$role} {$url}");
                }
            }
        }
    }

    /** Every address without an id in it, also ones added later. A page must not replace what the menu around it needs, or the screen goes blank. */
    private function openTheRest(User $user): void
    {
        $opened = 0;
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || $route->parameterNames() || ! in_array('auth', $route->gatherMiddleware(), true) || in_array($route->uri(), ['settings/logo'], true) || str_starts_with($route->uri(), 'user/')) {
                continue;
            }
            $answer = $this->get('/'.ltrim($route->uri(), '/'));
            $this->assertContains($answer->getStatusCode(), $user->isAdmin() ? [200, 302] : [200, 302, 403], "{$user->role} {$route->uri()}");
            if ($answer->getStatusCode() === 200 && str_contains((string) $answer->headers->get('Content-Type'), 'text/html')) {
                $props = $answer->viewData('page')['props'];
                $this->assertTrue(isset($props['company']['theme'], $props['company']['name'], $props['user']['role'], $props['lookups']['users'], $props['dueTasks']), "{$route->uri()} replaces shared details.");
                $opened++;
            }
        }
        $this->assertGreaterThan(15, $opened);
    }
}
