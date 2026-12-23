<?php

// Six workers handle events about the same online payment at the same moment. The money must be booked once.
// PHPUnit cannot test this: it needs separate processes that really compete for the database.

use App\Models\Company;
use App\Models\Connection;
use App\Models\PayLink;
use App\Services\CompanySetup;
use App\Services\Leads;
use App\Services\PayLinks;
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

config(['queue.default' => 'null']); // only the booking is tested here

if (isset($argv[1])) {
    app(Tenant::class)->set(Company::firstOrFail());
    $c = Connection::firstOrFail();
    usleep((int) max(0, ($argv[1] - microtime(true)) * 1e6));
    foreach (PayLink::orderBy('id')->get() as $link) {
        PayLinks::fromHook(['event' => $argv[2] % 2 ? 'payment.captured' : 'payment_link.paid', 'link' => $argv[2] % 2 ? null : ['id' => $link->provider_id],
            'payment' => ['id' => "pay_{$link->id}", 'order_id' => $link->order_id, 'amount' => 50000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'method' => 'upi', 'created_at' => time()]], $c);
    }
    exit;
}

Artisan::call('migrate:fresh', ['--force' => true]);
CompanySetup::create(['name' => 'Race', 'state_code' => '06'], ['name' => 'Race', 'email' => 'race@example.test', 'password' => 'correct-horse-12']);
Connection::create(['provider' => 'razorpay', 'active' => true, 'config' => ['mode' => 'live', 'key_id' => 'rzp_live_x']]);
$lead = Leads::create(['name' => 'Race', 'phone' => '9000000001']);
for ($i = 1; $i <= 10; $i++) {
    PayLink::create(['lead_id' => $lead->id, 'reference' => "ref_{$i}", 'provider_id' => "plink_{$i}", 'order_id' => "order_{$i}", 'amount_paise' => 50000, 'status' => 'open', 'expires_at' => now()->addDay()]);
}
$start = microtime(true) + 1.5;
$workers = array_map(function ($n) use ($start) {
    $process = proc_open([...(basename(PHP_BINARY) === 'frankenphp' ? [PHP_BINARY, 'php-cli'] : [PHP_BINARY]), __FILE__, (string) $start, (string) $n], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

    return [$process, $pipes[1]];
}, range(1, 6));
$said = '';
foreach ($workers as [$process, $pipe]) {
    $said .= stream_get_contents($pipe);
    proc_close($process);
}
$booked = DB::table('payments')->count();
$good = trim($said) === '' && $booked === 10 && DB::table('online_payments')->whereNotNull('payment_id')->count() === 10 && DB::table('number_sequences')->where('kind', 'receipt')->value('last') === 10;
echo $good ? "OK (10 payments, each booked once)\n" : "FAILED: {$booked} payments booked instead of 10\n".substr($said, 0, 2000)."\n";
exit($good ? 0 : 1);
