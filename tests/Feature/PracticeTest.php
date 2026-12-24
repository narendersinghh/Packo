<?php

namespace Tests\Feature;

use Practice\PracticeProvider;
use Tests\TestCase;

class PracticeTest extends TestCase
{
    public function test_practice_mode_never_starts_outside_a_developers_computer(): void
    {
        $this->get('/practice')->assertNotFound();
        $this->get('/practice/pay/plink_x')->assertNotFound();
        foreach (['production', 'staging', 'testing'] as $env) {
            $this->app['env'] = $env;
            try {
                (new PracticeProvider($this->app))->boot();
                $this->fail("Practice mode started in {$env}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('your own computer', $e->getMessage());
            }
        }
    }
}
