<?php

namespace Database\Seeders;

use App\Models\Call;
use App\Models\Company;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Quotation;
use App\Models\Source;
use App\Models\Stage;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\Task;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\Billing;
use App\Services\CompanySetup;
use App\Services\Leads;
use App\Services\Numbers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Made-up data for trying Packo on your own computer. Never run on the live server. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('Demo data is blocked on the live server.');
        }
        mt_srand(7);
        $password = env('DEMO_PASSWORD') ?: throw new \RuntimeException('Set DEMO_PASSWORD in .env first.');
        $admin = CompanySetup::create(['name' => 'Demo Packers and Movers', 'phone' => '98100 00001', 'email' => 'office@demo.example', 'address' => "Plot 12, Sector 14\nGurugram 122001", 'state_code' => '06', 'gstin' => '06AAAAA0000A1Z5'],
            ['name' => 'Asha Verma', 'email' => 'admin@demo.example', 'password' => $password, 'in_rotation' => false]);
        auth()->setUser($admin);
        $company = Company::findOrFail($admin->company_id);
        $company->update(['settings' => ['quotation_terms' => "Prices are for the items listed.\nThe advance confirms your date.", 'invoice_terms' => 'Payment is due before unloading.', 'lr_terms' => "Goods are carried at the risk shown above.\nReport loss or damage in writing at delivery.",
            'rates' => ['base_charge' => 3000, 'included_km' => 20, 'per_km' => 22, 'transport_per_cft' => 12, 'packing_per_cft' => 8, 'loading_per_cft' => 4, 'unloading_per_cft' => 4, 'floor_per_cft' => 1, 'car' => 9000, 'bike' => 3500, 'insurance_percent' => 1.5]]]);
        TaxRule::query()->update(['confirmed' => true]);
        $people = [];
        foreach ([['Ravi Mehta', 'manager'], ['Neha Joshi', 'sales'], ['Imran Khan', 'sales']] as [$name, $role]) {
            $people[] = User::create(['company_id' => $company->id, 'name' => $name, 'email' => strtolower(strtok($name, ' ')).'@demo.example', 'role' => $role, 'password' => $password, 'in_rotation' => $role === 'sales']);
        }
        $first = ['Aarav', 'Ishita', 'Rohan', 'Meera', 'Kabir', 'Sneha', 'Dev', 'Pooja', 'Nikhil', 'Tanvi', 'Yash', 'Divya', 'Varun', 'Simran'];
        $last = ['Nair', 'Bansal', 'Iyer', 'Kapoor', 'Reddy', 'Malhotra', 'Gill', 'Bhatt', 'Arora', 'Mishra', 'Das'];
        $cities = [['Gurugram', '06', '122001'], ['New Delhi', '07', '110001'], ['Noida', '09', '201301'], ['Jaipur', '08', '302001'], ['Pune', '27', '411001'], ['Bengaluru', '29', '560001'], ['Mumbai', '27', '400001']];
        $stages = Stage::orderBy('position')->get();
        $pick = fn ($a) => $a[mt_rand(0, count($a) - 1)];
        $sources = Source::pluck('id')->all();
        $reasons = LostReason::pluck('id')->all();

        for ($i = 0; $i < 60; $i++) {
            $from = $pick($cities);
            $to = $pick($cities);
            $created = now()->subDays(mt_rand(0, 45))->subMinutes(mt_rand(0, 600));
            auth()->setUser($admin);
            $lead = Leads::create(['name' => $pick($first).' '.$pick($last), 'phone' => '90000'.sprintf('%05d', $i * 37 + 11), 'source_id' => $pick($sources), 'move_type' => $i % 9 ? 'home' : 'office',
                'home_size' => $pick(['1 BHK', '2 BHK', '3 BHK', 'Villa']), 'move_date' => today()->addDays(mt_rand(1, 30)), 'pickup_address' => 'House '.mt_rand(1, 200).', Block '.chr(65 + $i % 6), 'pickup_city' => $from[0], 'pickup_state' => $from[1], 'pickup_pincode' => $from[2],
                'pickup_floor' => mt_rand(0, 5), 'pickup_lift' => (bool) mt_rand(0, 1), 'drop_city' => $to[0], 'drop_state' => $to[1], 'drop_pincode' => $to[2], 'drop_floor' => mt_rand(0, 8), 'drop_lift' => true, 'rating' => mt_rand(0, 5), 'value_paise' => mt_rand(8, 70) * 100000]);
            auth()->setUser($lead->owner);
            $target = $stages[$pick([0, 0, 1, 1, 2, 3, 3, 4, 5, 6])];
            for ($c = 0; $c < mt_rand(0, 3); $c++) {
                $outcome = $pick(['connected', 'connected', 'no_answer', 'busy']);
                Call::create(['lead_id' => $lead->id, 'user_id' => $lead->owner_id, 'phone' => $lead->phone, 'outcome' => $outcome, 'result' => $outcome === 'connected' ? $pick(['interested', 'call_back']) : null,
                    'duration_sec' => $outcome === 'connected' ? mt_rand(40, 420) : 0, 'started_at' => $created->copy()->addMinutes(20 + $c * 60)]);
            }
            if (in_array($target->kind, ['open', 'lost'], true)) {
                Leads::moveTo($lead, $target, $target->kind === 'lost' ? $pick($reasons) : null);
                if ($target->kind === 'open') {
                    $lead->update(['next_follow_up_at' => now()->addDays(mt_rand(-2, 5))->setTime(mt_rand(10, 17), 0)]);
                    if ($i % 2) {
                        Task::create(['lead_id' => $lead->id, 'assignee_id' => $lead->owner_id, 'title' => $pick(['Call back for confirmation', 'Send quotation', 'Plan home survey']), 'priority' => $pick(['low', 'medium', 'high']), 'due_at' => now()->addDays(mt_rand(-3, 5))->setTime(mt_rand(10, 17), 0)]);
                    }
                }
            } else {
                $this->book($lead, $target->kind === 'won', $i);
            }
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => $created, 'booked_at' => $lead->fresh()->booked_at ? min(now(), $created->copy()->addDays(2)) : null]);
        }
    }

    private function book(Lead $lead, bool $done, int $i): void
    {
        $survey = Survey::create(['lead_id' => $lead->id, 'surveyor_id' => $lead->owner_id, 'mode' => 'visit', 'status' => 'done', 'scheduled_at' => now()->subDay(), 'total_cft' => 215]);
        foreach ([['Bedroom', 'Double bed with box', 1, 70], ['Living room', 'Sofa, 3 seater', 1, 45], ['Other', 'Carton, large', 20, 5]] as $s) {
            SurveyItem::create(['survey_id' => $survey->id, 'room' => $s[0], 'name' => $s[1], 'qty' => $s[2], 'cft' => $s[3]]);
        }
        $rule = TaxRule::where('rate', $i % 2 ? 5 : 18)->where('mode', 'forward')->first();
        $move = DB::transaction(function () use ($lead, $rule, $survey) {
            $q = Quotation::create(['lead_id' => $lead->id, 'survey_id' => $survey->id, 'number' => Numbers::next('quotation'), 'issue_date' => today(), 'valid_until' => today()->addDays(15), 'customer_name' => $lead->name, 'customer_phone' => $lead->phone,
                'customer_address' => $lead->address('pickup'), 'place_of_supply' => $lead->pickup_state, 'moving_from' => $lead->address('pickup'), 'moving_to' => $lead->address('drop'), 'move_date' => $lead->move_date, 'total_cft' => 215, 'advance_paise' => 500000]);
            $q->setLines(Billing::withTax([['description' => 'Transport', 'qty' => 1, 'unit' => 'job', 'rate_paise' => 1200000, 'tax_rule_id' => $rule->id], ['description' => 'Packing, loading and unloading', 'qty' => 1, 'unit' => 'job', 'rate_paise' => mt_rand(4, 12) * 100000, 'tax_rule_id' => $rule->id]], today()->toDateString()), 50000);

            return Billing::accept($q, $lead->name, null);
        });
        Billing::receive($lead, ['kind' => 'receipt', 'amount_paise' => 500000, 'mode' => 'upi', 'reference' => 'DEMO'.$i, 'received_on' => today()->subDays($i % 20)->toDateString()]);
        if ($done) {
            $move->update(['status' => 'delivered', 'vehicle_number' => 'HR55AB'.sprintf('%04d', $i), 'delivered_at' => now()]);
            Leads::reach($lead->fresh('stage'), 'won');
        }
    }
}
