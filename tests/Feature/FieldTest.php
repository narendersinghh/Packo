<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\DeliveryProof;
use App\Models\Feedback;
use App\Models\Invoice;
use App\Models\JobPhoto;
use App\Models\Lead;
use App\Models\Move;
use App\Models\MoveLink;
use App\Models\PackingItem;
use App\Models\RiskCover;
use App\Models\StorageBill;
use App\Models\StoredGoods;
use App\Models\Task;
use App\Services\Billing;
use App\Services\JobClaims;
use App\Services\Moving;
use App\Services\StorageBilling;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FieldTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function job(array $data = [], ?Lead $lead = null): Move
    {
        $lead ??= $this->lead();
        $this->post("/leads/{$lead->id}/jobs")->assertRedirect();
        $move = $lead->moves()->latest('id')->first();
        $move->update(['loading_date' => today(), 'delivery_date' => today()->addDays(3), 'vehicle_number' => 'HR55AB0001', 'driver_name' => 'Ravi', 'driver_phone' => '9000000077', 'instructions' => 'Secret gate code', ...$data]);

        return $move;
    }

    private function settings(array $data = []): void
    {
        $this->put('/moving-settings', ['fov_percent' => 3, 'insurance_percent' => 1.5, 'claim_days' => 10, 'review_url' => 'https://g.page/r/abc/review', ...$data])->assertSessionHasNoErrors();
        // The next request reads the company again, as in real life.
        $this->on($this->admin = $this->admin->fresh());
    }

    private function trackLink(Move $move, array $data = []): string
    {
        $r = $this->post("/jobs/{$move->id}/track-link", ['expires_on' => today()->addDays(30)->toDateString(), 'shares' => array_keys(MoveLink::SHARES), ...$data])->assertSessionHasNoErrors();

        return parse_url($r->getSession()->get('link'), PHP_URL_PATH);
    }

    /** @return array{0: string, 1: string} */
    private function crewLink(Move $move): array
    {
        $r = $this->post("/jobs/{$move->id}/crew-link", ['person' => 'Ravi'])->assertSessionHasNoErrors();
        preg_match('/PIN: (\d{4})/', $r->getSession()->get('success'), $m);

        return [parse_url($r->getSession()->get('link'), PHP_URL_PATH), $m[1]];
    }

    /** Nobody is signed in and no company is known, as for a customer or a driver. */
    private function outside(): void
    {
        auth()->logout();
        app(Tenant::class)->set(null);
    }

    private function enter(string $path, string $pin): void
    {
        $r = $this->post("{$path}/pin", ['pin' => $pin])->assertSessionHasNoErrors();
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'crew_'));
        $this->assertTrue($cookie->isHttpOnly());
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    private function signature(bool $empty = false): UploadedFile
    {
        $i = imagecreatetruecolor(900, 400);
        imagefill($i, 0, 0, imagecolorallocate($i, 255, 255, 255));
        if (! $empty) {
            imagesetthickness($i, 5);
            imageline($i, 100, 100, 700, 300, imagecolorallocate($i, 16, 24, 40));
        }
        ob_start();
        imagepng($i);

        return UploadedFile::fake()->createWithContent('signature.png', ob_get_clean());
    }

    public function test_the_tracking_page_shows_only_what_the_customer_may_see(): void
    {
        $move = $this->job(['crew' => 'Hidden crew names']);
        $move->lead->log('note', 'Internal note about the customer');
        $path = $this->trackLink($move);
        $this->assertStringNotContainsString(basename($path), json_encode(DB::table('move_links')->get()).json_encode(DB::table('audit_logs')->get()));
        $this->outside();

        $r = $this->get($path)->assertOk()->assertSee('First Movers')->assertSee('Booked')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertDontSee('HR55AB0001')->assertDontSee('9000000077')->assertDontSee('Secret gate code')->assertDontSee('Internal note')->assertDontSee('Hidden crew names')->assertDontSee('Ravi');
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertDoesNotMatchRegularExpression('/ style=|<script(?![^>]*src)|onclick=/i', $r->getContent());

        $this->on($this->admin);
        $move->update(['status' => 'in_transit']);
        $this->outside();
        $this->get($path)->assertSee('On the way')->assertSee('HR55AB0001')->assertSee('tel:9000000077', false)->assertDontSee('Ravi');
    }

    public function test_tracking_links_can_be_replaced_switched_off_and_expire(): void
    {
        $move = $this->job();
        $old = $this->trackLink($move);
        $new = $this->trackLink($move);
        $this->get($old)->assertStatus(410);
        $this->get($new)->assertOk();
        $this->get('/track/'.str_repeat('a', 48))->assertNotFound();
        // A crew link is not a customer link, and the other way round.
        $this->get(str_replace('/track/', '/crew/', $new))->assertNotFound();
        $this->travel(31)->days();
        $this->get($new)->assertStatus(410);
        $this->travelBack();
        $this->put("/jobs/{$move->id}/track-link", ['active' => false])->assertSessionHasNoErrors();
        $this->get($new)->assertStatus(410)->assertSee('This link has ended');
    }

    public function test_the_customer_opens_only_shared_documents_of_this_job(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $q = $lead->quotations()->first();
        $move = Billing::accept($q, 'Asha', null);
        Billing::receive($lead, ['kind' => 'receipt', 'amount_paise' => 180000, 'mode' => 'upi', 'received_on' => today()->toDateString()]);
        $path = $this->trackLink($move, ['shares' => ['quotation', 'invoice', 'receipt']]);
        $this->get($path)->assertSee('₹10,000')->assertSee('Left to pay');
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = $lead->invoices()->first();
        $this->get("{$path}/open/invoice/{$invoice->id}")->assertNotFound();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();

        $other = $this->job([], $this->lead(['phone' => '9000000003']));
        $this->post("/leads/{$other->lead_id}/invoices");
        $foreign = $other->invoices()->first();
        DB::table('invoices')->where('id', $foreign->id)->update(['status' => 'issued', 'number' => 'X/1']);
        $this->outside();
        $this->get($path)->assertSee('Amount due')->assertSee('₹10,000')->assertSee('Invoice '.$invoice->fresh()?->number);
        $this->assertSame('%PDF', substr($this->get("{$path}/open/invoice/{$invoice->id}")->assertOk()->getContent(), 0, 4));
        $this->get("{$path}/open/quotation/{$q->id}")->assertOk();
        $this->get("{$path}/open/receipt/".DB::table('payments')->value('id'))->assertOk();
        $this->get("{$path}/open/invoice/{$foreign->id}")->assertNotFound();
        $this->get("{$path}/open/packing/{$move->id}")->assertNotFound();
        $this->get("{$path}/open/salary/1")->assertNotFound();
    }

    public function test_the_crew_needs_the_pin_and_guessing_is_stopped(): void
    {
        $move = $this->job();
        [$path, $pin] = $this->crewLink($move);
        $wrong = $pin === '1111' ? '2222' : '1111';
        $this->outside();
        $this->get($path)->assertOk()->assertSee('Enter your PIN')->assertDontSee('Asha Nair')->assertDontSee($move->number);
        $this->post("{$path}/status", ['status' => 'packing'])->assertRedirect($path);
        $this->postJson("{$path}/status", ['status' => 'packing'])->assertUnauthorized();
        for ($i = 0; $i < 5; $i++) {
            $this->post("{$path}/pin", ['pin' => $wrong])->assertSessionHasErrors('pin');
        }
        // The right PIN does not help during the wait.
        $this->post("{$path}/pin", ['pin' => $pin])->assertSessionHasErrors('pin');
        $this->travel(16)->minutes();
        $this->enter($path, $pin);
        $this->get($path)->assertOk()->assertSee('Asha Nair')->assertSee('Secret gate code');
        $this->assertSame(0, (int) DB::table('move_links')->value('pin_tries'));

        // Another link does not open with this phone's pass, and 15 wrong tries end a link.
        $this->on($this->admin);
        [$second] = $this->crewLink($move);
        $this->outside();
        $this->get($second)->assertSee('Enter your PIN');
        app(Tenant::class)->set($this->admin->company);
        $link = MoveLink::latest('id')->first();
        $link->forceFill(['pin_hash' => bcrypt('1234')])->save();
        for ($i = 0; $i < 14; $i++) {
            $this->assertContains($link->tryPin('9999'), ['wrong', 'locked']);
            $this->travel(16)->minutes();
        }
        $this->assertSame('off', $link->tryPin('9999'));
        $this->get($second)->assertStatus(410);
    }

    public function test_the_crew_link_works_only_on_the_days_of_the_job(): void
    {
        $move = $this->job(['loading_date' => today()->addDays(5), 'delivery_date' => today()->addDays(8)]);
        [$path, $pin] = $this->crewLink($move);
        $this->get($path)->assertStatus(410)->assertSee('Not open yet');
        $this->travel(4)->days();
        $this->get($path)->assertOk();
        $this->travel(12)->days();
        $this->get($path)->assertStatus(410);
        $this->post("{$path}/pin", ['pin' => $pin])->assertStatus(410);
        $this->travelBack();
        $move->update(['loading_date' => today(), 'status' => 'cancelled']);
        $this->get($path)->assertStatus(410);
    }

    public function test_the_crew_does_the_whole_delivery_and_repeats_change_nothing(): void
    {
        $move = $this->job();
        $other = $this->job([], $this->lead(['phone' => '9000000003']));
        foreach ([$move, $move, $other] as $n => $m) {
            PackingItem::create(['move_id' => $m->id, 'position' => $n + 1, 'contents' => "Carton {$n}"]);
        }
        [$a, $b, $foreign] = PackingItem::orderBy('id')->pluck('id')->all();
        [$path, $pin] = $this->crewLink($move);
        $this->outside();
        $this->enter($path, $pin);
        $this->postJson("{$path}/proof", ['receiver_name' => 'Asha', 'relation' => 'self', 'key' => 'p1', 'signature' => $this->signature()])->assertStatus(409);
        foreach (['packing', 'loaded', 'packing', 'loaded', 'in_transit'] as $s) {
            $this->postJson("{$path}/status", ['status' => $s])->assertOk();
        }
        $this->postJson("{$path}/status", ['status' => 'delivered'])->assertUnprocessable();
        $this->assertSame('in_transit', DB::table('moves')->where('id', $move->id)->value('status'));

        $this->postJson("{$path}/packages", ['items' => [$a => ['loaded' => '1', 'delivered' => '1', 'contents' => 'Changed'], $b => ['loaded' => '1'], $foreign => ['loaded' => '1']]])->assertOk();
        $this->assertSame([[1, 1], [1, 0], [0, 0]], DB::table('packing_items')->orderBy('id')->get()->map(fn ($p) => [$p->loaded, $p->delivered])->all());
        $this->assertSame(0, DB::table('packing_items')->where('contents', 'Changed')->count());

        for ($i = 0; $i < 2; $i++) {
            $this->postJson("{$path}/photos", ['stage' => 'delivery', 'key' => 'photo-1', 'photo' => UploadedFile::fake()->image('a.jpg', 2400, 1200)])->assertOk();
            $this->postJson("{$path}/problem", ['name' => 'TV', 'problem' => 'damaged', 'note' => 'Screen cracked', 'key' => 'claim-1'])->assertOk();
            $this->postJson("{$path}/photos", ['stage' => 'damage', 'claim_key' => 'claim-1', 'key' => 'photo-2', 'photo' => UploadedFile::fake()->image('b.jpg')])->assertOk();
        }
        $this->postJson("{$path}/photos", ['stage' => 'transit', 'photo' => UploadedFile::fake()->createWithContent('x.jpg', '<?php echo 1;')])->assertUnprocessable();
        $this->assertSame([2, 1], [DB::table('job_photos')->count(), DB::table('claims')->count()]);

        $form = fn () => ['receiver_name' => 'Asha Nair', 'relation' => 'family', 'place' => 'Pune', 'remarks' => 'TV screen cracked', 'key' => 'proof-1', 'signed_at' => now()->subHours(3)->toIso8601String(), 'signature' => $this->signature()];
        $this->postJson("{$path}/proof", [...$form(), 'signature' => $this->signature(true)])->assertUnprocessable();
        $this->postJson("{$path}/proof", $form())->assertOk();
        $this->postJson("{$path}/proof", $form())->assertOk();
        $this->postJson("{$path}/proof", [...$form(), 'key' => 'other'])->assertStatus(409);
        $this->postJson("{$path}/packages", ['items' => [$b => ['delivered' => '1']]])->assertStatus(409);
        $this->postJson("{$path}/photos", ['stage' => 'delivery', 'key' => 'late', 'photo' => UploadedFile::fake()->image('c.jpg')])->assertStatus(409);
        $this->get($path)->assertOk()->assertSee('Signed by Asha Nair');

        $this->on($this->admin);
        $proof = DeliveryProof::sole();
        $this->assertSame('delivered', $move->fresh()->status);
        $this->assertSame('won', $move->lead->fresh()->stage->kind);
        $this->assertTrue($proof->signed_at->lt(now()->subHours(2)));
        $this->assertSame([true, false], array_column($proof->packages, 'delivered'));
        $this->assertSame([1600, $proof->id], [getimagesizefromstring(Storage::disk('local')->get(JobPhoto::where('stage', 'delivery')->value('path')))[0], JobPhoto::where('stage', 'delivery')->value('delivery_proof_id')]);
        // One signature file: the repeated and refused ones are removed again.
        $this->assertCount(3, Storage::disk('local')->allFiles("companies/{$move->company_id}/moves/{$move->id}"));
        $this->assertSame('%PDF', substr($this->get("/delivery-proofs/{$proof->id}/pdf")->assertOk()->getContent(), 0, 4));
        $this->delete('/job-photos/'.JobPhoto::where('stage', 'delivery')->value('id'))->assertStatus(409);
        $this->assertSame(1, Task::where('title', 'like', 'Check damage claim%')->count());
        $this->expectException(\LogicException::class);
        $proof->update(['receiver_name' => 'Somebody else']);
    }

    public function test_a_page_opened_earlier_in_the_office_does_not_undo_crew_ticks(): void
    {
        $move = $this->job();
        $this->put("/jobs/{$move->id}/packing", ['items' => [['contents' => 'Bed', 'qty' => 1], ['contents' => 'Sofa', 'qty' => 1]]]);
        $seen = $move->packingItems()->get()->toArray();
        $this->travel(5)->minutes();
        $move->packingItems()->first()->update(['loaded' => true]);
        $seen[0]['contents'] = 'Bed with box';
        $this->put("/jobs/{$move->id}/packing", ['items' => [$seen[0], ['contents' => 'Chair', 'qty' => 2]]])->assertSessionHasNoErrors();
        $this->assertSame([['Bed with box', true], ['Chair', false]], $move->packingItems()->get()->map(fn ($p) => [$p->contents, $p->loaded])->all());
        $this->assertSame($seen[0]['id'], $move->packingItems()->first()->id);
    }

    public function test_delivery_is_announced_once_with_a_link_for_feedback(): void
    {
        $move = $this->job();
        foreach (['delivered', 'in_transit', 'delivered', 'closed'] as $s) {
            $this->post("/jobs/{$move->id}/status", ['status' => $s]);
        }
        $this->assertSame(1, MoveLink::where('kind', 'track')->count());
        $this->assertNotNull($move->fresh()->delivered_told_at);
        // When staff switched the link off, delivery does not open it again.
        $second = $this->job([], $this->lead(['phone' => '9000000003']));
        $this->trackLink($second);
        $this->put("/jobs/{$second->id}/track-link", ['active' => false]);
        $this->post("/jobs/{$second->id}/status", ['status' => 'delivered']);
        $this->assertSame(0, MoveLink::where(['move_id' => $second->id, 'active' => true])->count());
    }

    public function test_the_customer_declares_value_and_the_admin_sets_the_percentage(): void
    {
        $move = $this->job();
        $form = ['kind' => 'fov', 'percent' => 0.1, 'charge_paise' => 1, 'items' => [['name' => 'Television', 'qty' => 1, 'paise' => 5000000], ['name' => 'Fridge', 'qty' => 1, 'paise' => 3000050]]];
        $this->post("/jobs/{$move->id}/risk", $form)->assertStatus(409);
        $this->settings();
        $this->post("/jobs/{$move->id}/risk", $form)->assertRedirect();
        $cover = RiskCover::sole();
        $this->assertSame([8000050, 240002, 3.0], [$cover->declared_paise, $cover->charge_paise, $cover->percent]);
        $path = $this->trackLink($move);
        $old = $cover->fingerprint();
        $this->put("/risk-covers/{$cover->id}", [...$form, 'items' => [['name' => 'Television', 'qty' => 1, 'paise' => 4000000]]])->assertSessionHasNoErrors();

        $this->outside();
        $this->get($path)->assertSee('This is not an insurance policy')->assertSee('₹1,200');
        $this->post("{$path}/risk", ['answer' => 'accept', 'name' => 'Asha Nair', 'agree' => '1', 'seen' => $old])->assertSessionHasErrors('seen');
        app(Tenant::class)->set($this->admin->company);
        $seen = $cover->fresh()->fingerprint();
        $this->post("{$path}/risk", ['answer' => 'accept', 'name' => 'Asha Nair', 'seen' => $seen])->assertSessionHasErrors('agree');
        $this->post("{$path}/risk", ['answer' => 'accept', 'name' => 'Asha Nair', 'agree' => '1', 'seen' => $seen])->assertSessionHasNoErrors();
        $this->assertSame('%PDF', substr($this->get("{$path}/open/risk/{$cover->id}")->assertOk()->getContent(), 0, 4));

        $this->on($this->admin);
        $this->assertSame(['accepted', 'link', 'Asha Nair'], array_values($cover->fresh()->only('status', 'decided_how', 'decided_by')));
        $this->put("/risk-covers/{$cover->id}", $form)->assertStatus(409);
        $this->put("/risk-covers/{$cover->id}/policy", ['insurer' => 'X', 'policy_number' => '1'])->assertStatus(409);
        // Only a manager may replace what the customer accepted.
        $this->on($this->sales)->post("/jobs/{$move->id}/risk", $form)->assertForbidden();
        $this->on($this->admin)->post("/jobs/{$move->id}/risk", ['kind' => 'insurance', 'items' => $form['items']])->assertSessionHasErrors('insurer');
        $this->post("/jobs/{$move->id}/risk", ['kind' => 'insurance', 'insurer' => 'Example Insurance', 'items' => $form['items']])->assertSessionHasNoErrors();
        $new = RiskCover::latest('id')->first();
        $this->assertSame(['replaced', 1.5], [$cover->fresh()->status, $new->percent]);
        $this->post("/risk-covers/{$new->id}/answer", ['status' => 'accepted', 'name' => 'Asha Nair', 'on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->put("/risk-covers/{$new->id}/policy", ['insurer' => 'Example Insurance', 'policy_number' => 'POL-1', 'policy_date' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->get("/risk-covers/{$new->id}/pdf")->assertOk();
    }

    public function test_a_customer_claim_is_kept_once_and_a_manager_decides(): void
    {
        $move = $this->job(['status' => 'booked']);
        $path = $this->trackLink($move);
        $form = fn () => ['name' => 'Asha Nair', 'key' => 'k1', 'details' => 'Broken on arrival', 'items' => [['name' => 'Mirror', 'problem' => 'damaged', 'rupees' => '2500.50'], ['name' => '', 'problem' => 'damaged', 'rupees' => ''], ['name' => 'Lamp', 'problem' => 'missing', 'rupees' => '']], 'photos' => [UploadedFile::fake()->image('m.jpg')]];
        $this->post("{$path}/claim", $form())->assertStatus(409);
        $this->post("/jobs/{$move->id}/status", ['status' => 'delivered']);
        $this->outside();
        $this->post("{$path}/claim", [...$form(), 'items' => [['name' => 'Mirror', 'problem' => 'damaged', 'rupees' => 'abc']]])->assertSessionHasErrors('items.0.paise');
        $this->post("{$path}/claim", $form())->assertSessionHasNoErrors();
        $this->post("{$path}/claim", $form())->assertSessionHasNoErrors();
        $this->travel(16)->days();
        $this->post("{$path}/claim", [...$form(), 'key' => 'k2'])->assertStatus(409);
        $this->travelBack();

        $this->on($this->admin);
        $claim = Claim::sole();
        $this->assertSame(['CLM/', 250050, 2, 'customer'], [substr($claim->number, 0, 4), $claim->claimed_paise, count($claim->items), $claim->source]);
        $this->assertSame(1, $claim->photos()->count());
        $this->on($this->sales);
        $this->post("/claims/{$claim->id}/status", ['status' => 'approved', 'settled_paise' => 100])->assertForbidden();
        $this->post("/claims/{$claim->id}/status", ['status' => 'checking'])->assertSessionHasNoErrors();
        $this->on($this->admin);
        $this->post("/claims/{$claim->id}/status", ['status' => 'settled', 'settled_on' => today()->toDateString()])->assertStatus(409);
        $this->post("/claims/{$claim->id}/status", ['status' => 'rejected'])->assertSessionHasErrors('decision_note');
        $this->assertSame(0, JobClaims::settledPaise($move));
        $this->post("/claims/{$claim->id}/status", ['status' => 'approved', 'settled_paise' => 150000])->assertSessionHasNoErrors();
        $this->assertSame([150000, $this->admin->id], [JobClaims::settledPaise($move), $claim->fresh()->decided_by]);
        $this->put("/claims/{$claim->id}", ['items' => [['name' => 'X', 'problem' => 'other', 'paise' => 1]]])->assertStatus(409);
        $this->post("/claims/{$claim->id}/status", ['status' => 'settled', 'settled_on' => today()->toDateString(), 'settled_how' => 'UPI'])->assertSessionHasNoErrors();
        $this->assertSame(150000, JobClaims::settledPaise($move));
        $this->get('/claims?status=settled&source=customer&q=Asha')->assertInertia(fn ($p) => $p->where('claims.total', 1));
        $this->get('/claims?status=open')->assertInertia(fn ($p) => $p->where('claims.total', 0));
        $this->get("/claims/{$claim->id}")->assertOk();

        // "Paid" pressed by mistake: the agreed amount stays, only the payment is taken back.
        $this->on($this->sales)->post("/claims/{$claim->id}/status", ['status' => 'approved'])->assertForbidden();
        $this->on($this->admin)->post("/claims/{$claim->id}/status", ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', 150000, null, null], array_values($claim->fresh()->only('status', 'settled_paise', 'settled_on', 'settled_how')));
    }

    public function test_storage_makes_one_draft_invoice_a_month(): void
    {
        $this->travelTo('2026-01-31 09:00:00');
        $move = $this->job();
        $this->post("/jobs/{$move->id}/stored-goods", ['location' => 'Rack 4', 'packages' => 20, 'started_on' => '2026-01-31', 'first_bill_on' => '2026-01-31', 'monthly_paise' => 300000])->assertSessionHasNoErrors();
        $goods = StoredGoods::sole();
        $this->assertSame([1, 0], [StorageBilling::run(), StorageBilling::run()]);
        $this->travelTo('2026-03-31 09:00:00');
        $this->artisan('schedule:test', ['--name' => 'storage-invoices'])->assertSuccessful();
        $this->on($this->admin);
        StorageBilling::run();
        $this->assertSame([['2026-01-31', '2026-02-27'], ['2026-02-28', '2026-03-30'], ['2026-03-31', '2026-04-29']], StorageBill::orderBy('id')->get()->map(fn ($b) => [$b->period_from->toDateString(), $b->period_to->toDateString()])->all());
        $this->assertSame([3, 3], [Invoice::where('status', 'draft')->count(), Task::where('type', 'Payment')->count()]);
        $draft = Invoice::first();
        $this->assertSame(300000, $draft->total_paise);
        // It cannot go out before a person has chosen the tax rule.
        $this->post("/invoices/{$draft->id}/issue")->assertSessionHasErrors('status');
        $this->get("/invoices/{$draft->id}")->assertOk();
        $this->get('/warehouse?show=due')->assertInertia(fn ($p) => $p->where('rows.total', 1)->where('rows.data.0.drafts', 3));

        // A deleted draft is not made again by itself, only by a person, and only once.
        $this->delete("/invoices/{$draft->id}");
        StorageBilling::run();
        $this->assertSame(2, Invoice::count());
        $bill = StorageBill::whereNull('invoice_id')->sole();
        $this->post("/storage-bills/{$bill->id}/again")->assertRedirect();
        $this->post("/storage-bills/{$bill->id}/again")->assertStatus(409);

        $this->post("/stored-goods/{$goods->id}/release", ['packages' => 21, 'released_on' => '2026-03-31', 'released_to' => 'Asha'])->assertSessionHasErrors('packages');
        $this->post("/stored-goods/{$goods->id}/release", ['packages' => 12, 'released_on' => '2026-03-31', 'released_to' => 'Asha', 'monthly_paise' => 120000])->assertSessionHasNoErrors();
        $this->assertSame([8, 120000, 'active'], array_values($goods->fresh()->only('packages_left', 'monthly_paise', 'status')));
        $this->travelTo('2026-05-10 09:00:00');
        $this->post("/stored-goods/{$goods->id}/release", ['packages' => 8, 'released_on' => '2026-05-10', 'released_to' => 'Asha'])->assertSessionHasNoErrors();
        $this->assertSame([4, 120000, 'ended'], [StorageBill::count(), StorageBill::latest('id')->first()->amount_paise, $goods->fresh()->status]);
        $this->travelTo('2026-09-10 09:00:00');
        $this->assertSame(0, StorageBilling::run());
    }

    public function test_feedback_counts_once_and_everyone_gets_the_review_link(): void
    {
        $manager = $this->user('manager', 'boss@first.test');
        $this->settings();
        $move = $this->job();
        $happy = $this->job([], $this->lead(['phone' => '9000000003']));
        $path = $this->trackLink($move);
        $other = $this->trackLink($happy);
        $this->post("{$path}/feedback", ['rating' => 5])->assertStatus(409);
        foreach ([$move, $happy] as $m) {
            $this->post("/jobs/{$m->id}/status", ['status' => 'delivered']);
        }
        $this->outside();
        $this->get($path)->assertSee('How was your move?')->assertDontSee('g.page');
        $this->post("{$path}/feedback", ['rating' => 6])->assertSessionHasErrors('rating');
        $this->post("{$path}/feedback", ['rating' => 2, 'comment' => 'Late by a day'])->assertSessionHasNoErrors();
        $this->post("{$path}/feedback", ['rating' => 5])->assertSessionHasNoErrors();
        $this->post("{$other}/feedback", ['rating' => 5]);
        $this->get($path)->assertSee('We are sorry')->assertSee('https://g.page/r/abc/review');
        $this->get($other)->assertDontSee('We are sorry')->assertSee('https://g.page/r/abc/review');

        $this->on($this->admin);
        $this->assertSame([2, 5], Feedback::orderBy('id')->pluck('rating')->all());
        $this->assertSame([$manager->id], Task::where('title', 'like', 'Call %rated%')->pluck('assignee_id')->all());
        $this->get('/feedback?rating=unhappy')->assertInertia(fn ($p) => $p->where('rows.total', 1)->where('summary.average', 3.5));
        $this->put('/moving-settings', ['fov_percent' => 3, 'insurance_percent' => 1, 'claim_days' => 10, 'review_url' => 'https://google.com.evil.test/x'])->assertSessionHasErrors('review_url');
    }

    public function test_a_paper_proof_and_office_photos(): void
    {
        $move = $this->job();
        $this->post("/jobs/{$move->id}/photos", ['stage' => 'packing', 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertSessionHasNoErrors();
        $form = ['receiver_name' => 'Asha', 'relation' => 'self', 'signed_at' => now()->subHour()->format('Y-m-d\TH:i')];
        $this->post("/jobs/{$move->id}/proof", $form)->assertSessionHasErrors('paper');
        $this->post("/jobs/{$move->id}/proof", [...$form, 'paper' => UploadedFile::fake()->image('p.jpg')])->assertSessionHasNoErrors();
        $this->assertSame('delivered', $move->fresh()->status);
        $this->get('/delivery-proofs/'.DeliveryProof::value('id').'/pdf')->assertOk();
        $photo = JobPhoto::where('stage', 'packing')->sole();
        $this->get("/job-photos/{$photo->id}")->assertOk();
        $this->delete("/job-photos/{$photo->id}")->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($photo->path);
    }

    public function test_staff_reach_only_their_own_jobs_and_companies_stay_apart(): void
    {
        $this->settings();
        $lead = $this->lead(['owner_id' => $this->admin->id]);
        $move = $this->job([], $lead);
        [$crew] = $this->crewLink($move);
        $this->post("/jobs/{$move->id}/claims", ['items' => [['name' => 'TV', 'problem' => 'damaged', 'paise' => 100]]]);
        $this->post("/jobs/{$move->id}/risk", ['kind' => 'fov', 'items' => [['name' => 'TV', 'qty' => 1, 'paise' => 100000]]]);
        $this->post("/jobs/{$move->id}/stored-goods", ['location' => 'A', 'packages' => 2, 'started_on' => today()->toDateString(), 'first_bill_on' => today()->toDateString(), 'monthly_paise' => 100]);
        StorageBilling::run();
        $this->post("/jobs/{$move->id}/photos", ['stage' => 'packing', 'photos' => [UploadedFile::fake()->image('a.jpg')]]);
        $this->post("/jobs/{$move->id}/proof", ['receiver_name' => 'Asha', 'relation' => 'self', 'signed_at' => now()->format('Y-m-d H:i'), 'paper' => UploadedFile::fake()->image('p.jpg')])->assertSessionHasNoErrors();
        [$claim, $cover, $goods, $bill, $photo, $proof, $link] = [Claim::sole()->id, RiskCover::sole()->id, StoredGoods::sole()->id, StorageBill::sole()->id, JobPhoto::min('id'), DeliveryProof::sole()->id, MoveLink::where('kind', 'crew')->sole()->id];
        $calls = [['get', "/claims/{$claim}"], ['put', "/claims/{$claim}"], ['post', "/claims/{$claim}/status"], ['post', "/claims/{$claim}/photos"], ['put', "/risk-covers/{$cover}"], ['post', "/risk-covers/{$cover}/answer"], ['put', "/risk-covers/{$cover}/policy"],
            ['get', "/risk-covers/{$cover}/pdf"], ['put', "/stored-goods/{$goods}"], ['post', "/stored-goods/{$goods}/release"], ['post', "/storage-bills/{$bill}/again"], ['get', "/job-photos/{$photo}"], ['delete', "/job-photos/{$photo}"], ['get', "/delivery-proofs/{$proof}/pdf"],
            ['post', "/crew-links/{$link}/off"], ...array_map(fn ($u) => ['post', "/jobs/{$move->id}/{$u}"], ['track-link', 'crew-link', 'proof', 'photos', 'risk', 'claims', 'stored-goods']), ['put', "/jobs/{$move->id}/track-link"]];
        $this->on($this->sales);
        foreach ($calls as [$verb, $url]) {
            $this->assertSame(403, $this->$verb($url)->getStatusCode(), "sales {$verb} {$url}");
        }
        foreach (['/claims' => 'claims', '/warehouse' => 'rows', '/feedback' => 'rows'] as $url => $key) {
            $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where("{$key}.total", 0));
        }
        $this->get('/moving-settings')->assertForbidden();
        $this->put('/moving-settings', [])->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'));
        foreach ($calls as [$verb, $url]) {
            $this->assertSame(404, $this->$verb($url)->getStatusCode(), "other company {$verb} {$url}");
        }
        $this->get('/claims')->assertInertia(fn ($p) => $p->where('claims.total', 0));
        // A private link works for its own company, whoever is signed in.
        $this->get($crew)->assertOk()->assertSee('First Movers')->assertDontSee('Second Movers');
        auth()->logout();
        foreach (['/claims', '/warehouse', '/feedback', '/moving-settings'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
    }

    public function test_the_screens_open(): void
    {
        $move = $this->job();
        $this->crewLink($move);
        foreach ([$this->admin, $this->sales] as $user) {
            $this->on($user);
            foreach (["/jobs/{$move->id}", '/claims', '/claims?status=open', '/warehouse', '/warehouse?show=late', '/warehouse?show=ended&q=x', '/feedback', '/feedback?rating=happy'] as $url) {
                $this->get($url)->assertOk();
            }
        }
        $this->on($this->admin)->get('/moving-settings')->assertOk();
        $this->get("/jobs/{$move->id}")->assertInertia(fn ($p) => $p->has('extras.CustomerLink')->has('extras.CrewLinks.links', 1)->has('extras.Delivery')->has('extras.TransitRisk')->has('extras.Claims')->has('extras.Storage'));
        $this->assertSame($this->admin->id, Moving::manager()->id);
    }
}
