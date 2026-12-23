<?php

namespace App\Jobs;

use App\Models\Company;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Background work for one company. Subclasses put their work in run() and call parent::__construct(). */
abstract class CompanyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /** Wait longer after each failure: 10 seconds up to an hour. */
    public array $backoff = [10, 60, 600, 3600];

    public int $companyId;

    public function __construct()
    {
        $this->companyId = app(Tenant::class)->company()->id;
        $this->afterCommit();
    }

    final public function handle(): void
    {
        $tenant = app(Tenant::class);
        $before = $tenant->id() ? $tenant->company() : null;
        $tenant->set(Company::findOrFail($this->companyId));
        try {
            $this->run();
        } catch (Throwable $e) {
            // Reported while the company is still known, so that it appears in that company's error log.
            report($e);
            throw $e;
        } finally {
            $tenant->set($before);
        }
    }

    abstract protected function run(): void;
}
