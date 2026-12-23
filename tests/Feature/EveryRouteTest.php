<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\SavedView;
use App\Models\Survey;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Tries every address that names a record, as people who must not reach it. New addresses for these records are tried by themselves. */
class EveryRouteTest extends TestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document())->assertSessionHasNoErrors();
        $quotation = $lead->quotations()->first();
        $this->post("/quotations/{$quotation->id}/accept");
        $move = $lead->moves()->first();
        $this->post("/jobs/{$move->id}/lrs", ['issue_date' => today()->toDateString(), 'consignor_name' => 'Asha', 'consignee_name' => 'Asha', 'origin' => 'Gurugram', 'destination' => 'Pune', 'vehicle_number' => 'HR55AB1234', 'packages' => 3,
            'goods_description' => 'Goods', 'gross_weight_kg' => 900, 'freight_terms' => 'paid', 'freight_paise' => 0, 'declared_value_paise' => 0, 'risk' => 'owner', 'tax_payable_by' => 'transporter'])->assertSessionHasNoErrors();
        $this->post("/leads/{$lead->id}/invoices");
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 1000, 'mode' => 'cash', 'received_on' => today()->toDateString()]);
        $this->post("/leads/{$lead->id}/files", ['files' => [UploadedFile::fake()->image('a.jpg', 20, 20)]]);
        $this->ids = [
            'lead' => $lead->id, 'quotation' => $quotation->id, 'move' => $move->id, 'lr' => $move->lrs()->value('id'), 'invoice' => $lead->invoices()->value('id'), 'payment' => $lead->payments()->value('id'),
            'attachment' => $lead->attachments()->value('id'), 'survey' => Survey::create(['lead_id' => $lead->id])->id,
            'task' => Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->sales->id, 'title' => 'T', 'due_at' => now()])->id,
            'event' => Event::create(['lead_id' => $lead->id, 'user_id' => $this->sales->id, 'title' => 'E', 'starts_at' => now(), 'ends_at' => now()])->id,
            'view' => SavedView::create(['user_id' => $this->sales->id, 'name' => 'V', 'filters' => []])->id,
            'user' => $this->sales->id,
        ];
    }

    private function assertRefused(User $user, array $allowed): void
    {
        $this->on($user);
        $tried = 0;
        foreach (Route::getRoutes() as $route) {
            $names = $route->parameterNames();
            if (! $names || array_diff($names, array_keys($this->ids)) || ! in_array('auth', $route->gatherMiddleware(), true)
                || str_starts_with($route->uri(), 'vendor-payments/')) { // Another kind of payment; see EveryRouteTest.
                continue;
            }
            $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $this->ids[$m[1]], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->call($method, $path)->getStatusCode();
                $this->assertContains($status, $allowed, "{$method} {$path} answered {$status} to {$user->email}.");
                $tried++;
            }
        }
        $this->assertGreaterThan(40, $tried);
    }

    public function test_another_company_reaches_nothing(): void
    {
        $this->assertRefused($this->company('Second Movers', 'admin@second.test'), [404]);
    }

    public function test_another_sales_person_reaches_nothing(): void
    {
        $this->assertRefused($this->user('sales', 'other@first.test'), [403]);
    }
}
