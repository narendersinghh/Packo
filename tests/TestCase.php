<?php

namespace Tests;

use App\Models\Company;
use App\Models\Lead;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\CompanySetup;
use App\Services\Leads;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = $this->company('First Movers', 'admin@first.test');
        $this->sales = $this->user('sales', 'sales@first.test');
        $this->on($this->admin);
    }

    protected function company(string $name, string $email): User
    {
        $admin = CompanySetup::create(['name' => $name, 'state_code' => '06', 'address' => 'Gurugram', 'gstin' => '06AAAAA0000A1Z5'],
            ['name' => 'Admin', 'email' => $email, 'password' => 'correct-horse-12', 'in_rotation' => false]);
        $admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        TaxRule::query()->update(['confirmed' => true]);

        return $admin->fresh();
    }

    protected function user(string $role, string $email, array $more = []): User
    {
        $user = User::create(['company_id' => app(Tenant::class)->id(), 'name' => ucfirst($role), 'email' => $email, 'role' => $role, 'password' => 'correct-horse-12', ...$more]);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $user->fresh();
    }

    /** Act as this user, with their company set for direct service calls. */
    protected function on(User $user): static
    {
        app(Tenant::class)->set(Company::find($user->company_id));

        return $this->actingAs($user);
    }

    protected function lead(array $data = []): Lead
    {
        return Leads::create(['name' => 'Asha Nair', 'phone' => '9000000001', 'owner_id' => $this->sales->id, 'pickup_state' => '06', 'pickup_city' => 'Gurugram', 'drop_city' => 'Pune', ...$data])->fresh('stage');
    }

    protected function rule(float $rate = 18, string $mode = 'forward'): TaxRule
    {
        return TaxRule::where(['mode' => $mode])->where('rate', $rate)->firstOrFail();
    }

    protected function document(array $data = []): array
    {
        return ['issue_date' => today()->toDateString(), 'valid_until' => today()->addDays(10)->toDateString(), 'customer_name' => 'Asha Nair', 'place_of_supply' => '06', 'discount_paise' => 0,
            'lines' => [['description' => 'Transport', 'qty' => 1, 'rate_paise' => 1000000, 'tax_rule_id' => $this->rule()->id]], ...$data];
    }
}
