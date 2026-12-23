<?php

namespace App\Support;

use App\Models\Company;
use Throwable;

/** Runs scheduled work once for each company. An error in one company does not stop the others. */
class EveryCompany
{
    public static function run(callable $work): void
    {
        $tenant = app(Tenant::class);
        $before = $tenant->id() ? $tenant->company() : null;
        foreach (Company::lazyById() as $company) {
            $tenant->set($company);
            try {
                $work($company);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $tenant->set($before);
    }
}
