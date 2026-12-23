<?php

namespace App\Jobs;

use App\Connections\IndiaMart;
use App\Models\Connection;
use RuntimeException;

/** Asks IndiaMART for new leads. The next round makes up for one that fails, so it is tried only once. */
class PullIndiaMart extends CompanyJob
{
    public int $tries = 1;

    protected function run(): void
    {
        $c = Connection::for('india-mart');
        if (! $c?->get('pull_key')) {
            return;
        }
        try {
            (new IndiaMart)->pull($c);
            $c->worked();
        } catch (RuntimeException $e) {
            $c->failed($e->getMessage());
        }
    }
}
