<?php

namespace App\Services;

use App\Models\Company;
use App\Models\LibraryItem;
use App\Models\LostReason;
use App\Models\Source;
use App\Models\Stage;
use App\Models\TaxRule;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

class CompanySetup
{
    /** A new company with working lists and its first admin. Prices stay empty and tax rules stay unconfirmed. */
    public static function create(array $company, array $admin): User
    {
        return DB::transaction(function () use ($company, $admin) {
            $company = Company::create($company);
            app(Tenant::class)->set($company);

            foreach ([['New enquiry', '#0284c7', 'open', true], ['Contacted', '#7c3aed', 'open'], ['Survey planned', '#d97706', 'open'], ['Quotation sent', '#ea580c', 'open'],
                ['Booking confirmed', '#0d9488', 'booked'], ['Shifting done', '#16a34a', 'won'], ['Lost', '#dc2626', 'lost']] as $i => $s) {
                Stage::create(['name' => $s[0], 'color' => $s[1], 'kind' => $s[2], 'is_initial' => $s[3] ?? false, 'position' => $i]);
            }
            foreach (['WhatsApp', 'Facebook / Instagram', 'Google Ads', 'Website', 'IndiaMART', 'JustDial', 'Referral', 'Phone call', 'Walk-in'] as $name) {
                Source::create(['name' => $name]);
            }
            foreach (['Price too high', 'Chose another mover', 'Plan cancelled', 'No response', 'Date not available', 'Not a real enquiry'] as $name) {
                LostReason::create(['name' => $name]);
            }
            foreach ([
                ['Transport with LR, 5%', '996511', 5, 'forward', 'GTA service, 5% without input tax credit'],
                ['Transport with LR, 18%', '996511', 18, 'forward', 'GTA service, tax paid by the transporter'],
                ['Transport, tax paid by business customer', '996511', 5, 'reverse', 'Tax is payable by the recipient under reverse charge'],
                ['Household move for an individual, exempt', '996511', 0, 'exempt', 'Exempt service'],
                ['Packing only, 18%', '998540', 18, 'forward', null], ['Storage, 18%', '996729', 18, 'forward', null],
            ] as $t) {
                TaxRule::create(['name' => $t[0], 'sac' => $t[1], 'rate' => $t[2], 'mode' => $t[3], 'note' => $t[4], 'effective_from' => '2025-09-22']);
            }
            $items = [
                'Living room' => ['Sofa, 3 seater' => 45, 'Sofa, 2 seater' => 32, 'Armchair' => 18, 'Centre table' => 10, 'TV, up to 55 inch' => 10, 'TV unit' => 20, 'Bookshelf' => 20, 'Carpet, rolled' => 6],
                'Bedroom' => ['Double bed with box' => 70, 'Single bed' => 35, 'Mattress, double' => 30, 'Mattress, single' => 15, 'Wardrobe, 2 door' => 45, 'Wardrobe, 3 door' => 65, 'Dressing table' => 18, 'Side table' => 5, 'Study table' => 18],
                'Kitchen' => ['Refrigerator, single door' => 25, 'Refrigerator, double door' => 40, 'Microwave' => 5, 'Gas stove' => 4, 'Water purifier' => 3, 'Kitchen carton' => 5],
                'Dining' => ['Dining table, 4 seater' => 25, 'Dining table, 6 seater' => 35, 'Dining chair' => 6],
                'Other' => ['Washing machine' => 20, 'Air conditioner, split' => 12, 'Air conditioner, window' => 12, 'Air cooler' => 15, 'Cycle' => 15, 'Carton, large' => 5, 'Carton, medium' => 3, 'Suitcase' => 6, 'Plant pot' => 3],
                'Office' => ['Workstation' => 40, 'Office chair' => 12, 'Filing cabinet' => 18, 'Computer' => 5, 'Printer' => 6, 'Server rack' => 40],
            ];
            foreach ($items as $room => $list) {
                foreach ($list as $name => $cft) {
                    LibraryItem::create(['room' => $room, 'name' => $name, 'cft' => $cft]);
                }
            }

            return User::create([...$admin, 'company_id' => $company->id, 'role' => 'admin']);
        });
    }
}
