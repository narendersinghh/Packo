<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Move;
use App\Models\Quotation;
use App\Models\Survey;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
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
            if ($role !== 'admin') {
                foreach (['/team', '/settings', '/logs', '/logs/errors', '/connections'] as $url) {
                    $this->assertSame(403, $this->get($url)->getStatusCode(), "{$role} {$url}");
                }
            }
        }
    }
}
