<?php

// Six people take document numbers at the same moment. Every number must come out once, without gaps or errors.
// PHPUnit cannot test this: it needs separate processes that really compete for the database.

use App\Models\Company;
use App\Models\User;
use App\Services\CompanySetup;
use App\Services\Leads;
use App\Services\Numbers;
use App\Support\Tenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
if (! str_contains(DB::getDatabaseName(), 'test')) {
    exit("This empties the database, so it only runs on a test database.\n");
}

if (isset($argv[1])) {
    app(Tenant::class)->set(Company::firstOrFail());
    auth()->setUser(User::firstOrFail());
    usleep((int) max(0, ($argv[1] - microtime(true)) * 1e6));
    for ($i = 0; $i < 10; $i++) {
        echo DB::transaction(fn () => Numbers::next('invoice'))."\n";
        Leads::create(['name' => 'Race', 'phone' => '9'.str_pad((string) (getmypid() % 100000), 5, '0', STR_PAD_LEFT).sprintf('%04d', $i)]);
    }
    exit;
}

Artisan::call('migrate:fresh', ['--force' => true]);
CompanySetup::create(['name' => 'Race', 'state_code' => '06'], ['name' => 'Race', 'email' => 'race@example.test', 'password' => 'correct-horse-12']);
$start = microtime(true) + 1.5;
$command = [...(basename(PHP_BINARY) === 'frankenphp' ? [PHP_BINARY, 'php-cli'] : [PHP_BINARY]), __FILE__, (string) $start];
$people = array_map(function () use ($command) {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

    return [$process, $pipes[1]];
}, range(1, 6));
$lines = [];
foreach ($people as [$process, $pipe]) {
    $lines = [...$lines, ...array_filter(explode("\n", stream_get_contents($pipe)))];
    proc_close($process);
}
sort($lines);
$leads = DB::table('leads')->orderBy('number')->pluck('number')->all();
$good = count($lines) === 60 && str_ends_with($lines[0], '/0001') && str_ends_with($lines[59], '/0060') && count(array_unique($lines)) === 60 && $leads === range($leads[0] ?? 0, ($leads[0] ?? 0) + 59);
echo $good ? "OK (60 invoice numbers and 60 leads)\n" : 'FAILED: '.count($lines).' lines, '.count($leads)." leads\n".implode("\n", array_slice($lines, 0, 20))."\n";
exit($good ? 0 : 1);
