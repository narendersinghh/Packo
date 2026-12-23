<?php

// Six people put the same truck and driver on six different jobs at the same moment. Exactly one may succeed;
// the others must be told about the clash. PHPUnit cannot test this: it needs processes that really compete.
// Run: DB_DATABASE=packo_test_race php tests/race-assign.php

use App\Models\Company;
use App\Models\Move;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Worker;
use App\Services\Assignments;
use App\Services\CompanySetup;
use App\Services\Leads;
use App\Support\Tenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
if (! str_contains(DB::getDatabaseName(), 'test')) {
    exit("This empties the database, so it only runs on a test database.\n");
}

if (isset($argv[2])) {
    app(Tenant::class)->set(Company::firstOrFail());
    auth()->setUser(User::firstOrFail());
    $jobs = Move::orderBy('id')->skip((int) $argv[2] * 10)->take(10)->get();
    [$trucks, $drivers] = [Vehicle::orderBy('id')->pluck('id'), Worker::orderBy('id')->pluck('id')];
    usleep((int) max(0, ($argv[1] - microtime(true)) * 1e6));
    foreach ($jobs as $round => $job) {
        $row = fn (int $n) => ['vehicle_id' => $trucks[$round * 2 + $n], 'driver_id' => $drivers[$round * 2 + $n], 'from_date' => '2027-01-05', 'to_date' => '2027-01-07'];
        // Half of the people choose the two trucks in the other order.
        $rows = $argv[2] % 2 ? [$row(0), $row(1)] : [$row(1), $row(0)];
        try {
            Assignments::save($job, ['vehicles' => $rows, 'crew' => [], 'version' => Assignments::version(Assignments::current($job))], auth()->user());
            echo "{$round} saved\n";
        } catch (ValidationException $e) {
            echo "{$round} ".array_key_first($e->errors())."\n";
        }
    }
    exit;
}

Artisan::call('migrate:fresh', ['--force' => true]);
CompanySetup::create(['name' => 'Race', 'state_code' => '06'], ['name' => 'Race', 'email' => 'race@example.test', 'password' => 'correct-horse-12']);
$lead = Leads::create(['name' => 'Race', 'phone' => '9000000001']);
for ($i = 0; $i < 60; $i++) {
    Move::create(['lead_id' => $lead->id, 'number' => "RACE/{$i}", 'loading_date' => '2027-01-05', 'delivery_date' => '2027-01-07']);
}
for ($i = 0; $i < 20; $i++) {
    Vehicle::create(['number' => "TEST{$i}", 'type' => 'Truck']);
    Worker::create(['name' => "Driver {$i}", 'role' => 'driver']);
}
$start = microtime(true) + 1.5;
$people = array_map(function ($n) use ($start) {
    $command = [...(basename(PHP_BINARY) === 'frankenphp' ? [PHP_BINARY, 'php-cli'] : [PHP_BINARY]), __FILE__, (string) $start, (string) $n];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

    return [$process, $pipes[1]];
}, range(0, 5));
$lines = [];
foreach ($people as [$process, $pipe]) {
    $lines = [...$lines, ...array_filter(explode("\n", stream_get_contents($pipe)))];
    proc_close($process);
}
$count = array_count_values($lines);
$good = count($lines) === 60 && DB::table('job_vehicles')->count() === 20;
for ($round = 0; $round < 10; $round++) {
    $good = $good && ($count["{$round} saved"] ?? 0) === 1 && ($count["{$round} warnings"] ?? 0) === 5;
}
echo $good ? "OK (10 rounds, one booking in each)\n" : "FAILED\n".implode("\n", array_slice($lines, 0, 80))."\n";
exit($good ? 0 : 1);
