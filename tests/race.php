<?php

// Six people take document numbers at the same moment. Every number must come out once, without gaps or errors.
// Then several people press the same money button at once: one job, one invoice, and no money used or credited twice.
// PHPUnit cannot test this: it needs separate processes that really compete for the database.

use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\JobController;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\Billing;
use App\Services\CompanySetup;
use App\Services\Leads;
use App\Services\Numbers;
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

if (isset($argv[1])) {
    app(Tenant::class)->set(Company::firstOrFail());
    auth()->setUser(User::firstOrFail());
    [$lead, $invoice] = [Lead::first(), isset($argv[3]) ? Invoice::find($argv[3]) : null];
    usleep((int) max(0, ($argv[1] - microtime(true)) * 1e6));
    if (isset($argv[2])) {
        try {
            match ($argv[2]) {
                'job' => app(JobController::class)->store($lead), 'invoice' => app(InvoiceController::class)->store(request(), $lead), 'issue' => Billing::issue($invoice),
                'refund' => Billing::receive($lead, ['kind' => 'refund', 'amount_paise' => 1180000, 'mode' => 'upi', 'received_on' => today()->toDateString()]),
            };
        } catch (ValidationException) {
            // Refused, as it should be for the one who came second.
        }
        exit;
    }
    for ($i = 0; $i < 10; $i++) {
        echo DB::transaction(fn () => Numbers::next('invoice'))."\n";
        Leads::create(['name' => 'Race', 'phone' => '9'.str_pad((string) (getmypid() % 100000), 5, '0', STR_PAD_LEFT).sprintf('%04d', $i)]);
    }
    exit;
}

Artisan::call('migrate:fresh', ['--force' => true]);
CompanySetup::create(['name' => 'Race', 'state_code' => '06'], ['name' => 'Race', 'email' => 'race@example.test', 'password' => 'correct-horse-12']);
/** Starts one process for each entry, all at the same moment, and gives back what they printed. */
function together(array $people): array
{
    $start = (string) (microtime(true) + 1.5);
    $running = array_map(function ($arguments) use ($start) {
        $php = basename(PHP_BINARY) === 'frankenphp' ? [PHP_BINARY, 'php-cli'] : [PHP_BINARY];
        $process = proc_open([...$php, __FILE__, $start, ...array_map('strval', $arguments)], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

        return [$process, $pipes[1]];
    }, $people);
    $lines = [];
    foreach ($running as [$process, $pipe]) {
        $lines = [...$lines, ...array_filter(explode("\n", stream_get_contents($pipe)))];
        proc_close($process);
    }

    return $lines;
}
$lines = together(array_fill(0, 6, []));
sort($lines);
$leads = DB::table('leads')->orderBy('number')->pluck('number')->all();
$good = count($lines) === 60 && str_ends_with($lines[0], '/0001') && str_ends_with($lines[59], '/0060') && count(array_unique($lines)) === 60 && $leads === range($leads[0] ?? 0, ($leads[0] ?? 0) + 59);
echo $good ? "OK (60 invoice numbers and 60 leads)\n" : 'FAILED: '.count($lines).' lines, '.count($leads)." leads\n".implode("\n", array_slice($lines, 0, 20))."\n";

app(Tenant::class)->set(Company::firstOrFail());
auth()->setUser(User::firstOrFail());
Company::first()->update(['address' => 'Gurugram', 'gstin' => '06AAAAA0000A1Z5']);
app(Tenant::class)->set(Company::firstOrFail());
TaxRule::query()->update(['confirmed' => true]);
$lead = Lead::first();
$printed = together(array_fill(0, 4, ['job']));
$jobs = $lead->moves()->count();
$quotation = DB::transaction(function () use ($lead) {
    $q = Quotation::create(['lead_id' => $lead->id, 'number' => 'Q1', 'issue_date' => today(), 'valid_until' => today(), 'customer_name' => 'Race', 'place_of_supply' => '06']);
    $q->setLines(Billing::withTax([['description' => 'Move', 'qty' => 1, 'rate_paise' => 1000000, 'tax_rule_id' => TaxRule::where(['rate' => 18, 'mode' => 'forward'])->value('id')]], today()->toDateString()), 0);

    return $q;
});
Billing::accept($quotation, 'Race', null);
$printed = [...$printed, ...together(array_fill(0, 4, ['invoice']))];
$invoices = $lead->invoices()->get();
$invoice = $invoices->first();
Billing::receive($lead, ['kind' => 'receipt', 'amount_paise' => 1180000, 'mode' => 'upi', 'received_on' => today()->toDateString()]);
$printed = [...$printed, ...together([['issue', $invoice->id], ['refund']])];
$free = Billing::unallocated($lead->id);
$notes = array_map(function () use ($invoice) {
    $invoice = $invoice->fresh('lines');
    $note = $invoice->replicate(['number', 'issued_at', 'balance_paise']);
    $note->fill(['type' => 'credit_note', 'status' => 'draft', 'original_invoice_id' => $invoice->id])->save();
    $invoice->lines->each(fn ($l) => $l->replicate()->fill(['document_id' => $note->id])->save());

    return ['issue', $note->id];
}, [1, 2]);
$printed = [...$printed, ...together($notes)];
$found = ['jobs' => $jobs, 'invoices' => $invoices->count(), 'free money' => $free, 'credited' => $invoice->creditedPaise(), 'errors' => count($printed)];
$right = $found === ['jobs' => 1, 'invoices' => 1, 'free money' => 0, 'credited' => 1180000, 'errors' => 0];
echo $right ? "OK (money buttons pressed together)\n" : 'FAILED: '.json_encode($found)."\n".implode("\n", array_slice($printed, 0, 10))."\n";
exit($good && $right ? 0 : 1);
