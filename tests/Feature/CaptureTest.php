<?php

namespace Tests\Feature;

use App\Jobs\PullIndiaMart;
use App\Models\CapturedLead;
use App\Models\Connection;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Task;
use App\Models\WebForm;
use App\Services\LeadCapture;
use App\Services\Leads;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CaptureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function connect(string $provider, array $config = []): Connection
    {
        return Connection::create(['provider' => $provider, 'config' => $config, 'active' => true]);
    }

    /** A call from outside: nobody signed in and no company known. */
    private function outside(Connection $c): string
    {
        auth()->logout();
        app(Tenant::class)->set(null);

        return parse_url($c->hookUrl(), PHP_URL_PATH);
    }

    public function test_an_enquiry_becomes_a_lead_once_and_keeps_where_it_came_from(): void
    {
        $enquiry = ['external_id' => 'x1', 'name' => 'Ravi', 'phone' => '+91 98765-00001', 'move_date' => '05/01/2027', 'pickup_city' => 'Pune', 'pickup_pincode' => '4110', 'campaign' => 'Winter', 'campaign_id' => '77', 'landing_page' => 'https://movers.example/pune', 'answers' => ['Has a piano' => 'Yes']];
        $row = LeadCapture::take('google-ads', $enquiry);
        LeadCapture::take('google-ads', $enquiry);
        $lead = Lead::sole();
        $this->assertSame(['added', $lead->id, $lead->id, 'Winter'], [$row->result, $row->lead_id, $row->origin_lead_id, $row->campaign]);
        $this->assertSame(['9876500001', '2027-01-05', 'Google Ads', $this->sales->id], [$lead->phone, $lead->move_date->toDateString(), $lead->source->name, $lead->owner_id]);
        // What does not fit a field is kept as text.
        $this->assertStringContainsString('Pickup PIN code: 4110', $lead->requirements);
        $this->assertStringContainsString('Has a piano: Yes', $lead->requirements);
        $this->assertStringNotContainsString('Ravi', DB::table('captured_leads')->value('data'));
        // The next lead with only the campaign number gets the same name.
        $this->assertSame('Winter', LeadCapture::take('google-ads', ['external_id' => 'x2', 'phone' => '9876500002', 'campaign_id' => '77'])->campaign);
        $this->get("/leads/{$lead->id}")->assertOk()->assertSee('movers.example');
    }

    public function test_a_known_phone_joins_the_lead_and_a_lost_one_opens_again(): void
    {
        $lead = $this->lead(['phone' => '98765 00001', 'drop_city' => null]);
        $row = LeadCapture::take('india-mart', ['external_id' => 'a', 'name' => 'Asha', 'phone' => '09876500001', 'drop_city' => 'Delhi', 'pickup_city' => 'Mumbai', 'requirements' => 'Need a truck']);
        $this->assertSame([1, 'joined', null], [Lead::count(), $row->result, $row->origin_lead_id]);
        $this->assertSame(['Delhi', 'Gurugram'], [$lead->fresh()->drop_city, $lead->fresh()->pickup_city]);
        $this->assertStringContainsString('Need a truck', $lead->activities()->where('type', 'enquiry')->value('body'));
        LeadCapture::take('india-mart', ['external_id' => 'b', 'phone' => '9876500001']);
        $this->assertSame(1, Task::where('title', 'like', 'Enquired again%')->count());

        Leads::moveTo($lead->fresh('stage'), Leads::stage('lost'), LostReason::first()->id);
        $this->assertSame('reopened', LeadCapture::take('just-dial', ['external_id' => 'c', 'phone' => '9876500001', 'pickup_city' => 'Mumbai'])->result);
        $lead = $lead->fresh('stage');
        $this->assertTrue((bool) $lead->stage->is_initial);
        $this->assertSame(['Mumbai', null, null], [$lead->pickup_city, $lead->closed_at, $lead->lost_reason_id]);
    }

    public function test_bad_details_are_kept_and_can_be_corrected_only_by_managers_of_the_company(): void
    {
        $row = LeadCapture::take('google-sheets', ['external_id' => 'r', 'name' => 'Kiran', 'phone' => '12345', 'move_date' => 'next week']);
        $this->assertSame(['invalid', 0], [$row->result, Lead::count()]);
        $this->get('/captured')->assertOk()->assertSee('Kiran');
        $this->get('/captured?show=open&via=google-sheets&q=Kir')->assertOk()->assertSee('Kiran');
        $this->on($this->sales)->get('/captured')->assertForbidden();
        $this->post("/captured/{$row->id}/retry", ['phone' => '9876500009'])->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'))->post("/captured/{$row->id}/retry", ['phone' => '9876500009'])->assertNotFound();
        $this->get('/captured')->assertOk()->assertDontSee('Kiran');

        $this->on($this->admin)->post("/captured/{$row->id}/retry", ['phone' => '99'])->assertSessionHasErrors('phone');
        $this->post("/captured/{$row->id}/retry", ['name' => 'Kiran', 'phone' => '9876500009'])->assertSessionHas('success');
        $this->assertStringContainsString('Moving date: next week', Lead::sole()->requirements);
        $this->post("/captured/{$row->id}/retry", ['phone' => '9876500009'])->assertStatus(409);
    }

    public function test_free_headings_are_understood(): void
    {
        $m = LeadCapture::map(['Full Name' => 'A', 'Mobile No.' => 9876500001, 'Moving from' => 'Pune', 'Moving to' => 'Goa', 'Shifting date' => '2027-01-14T18:30:00.000Z', 'which_size_is_it?' => 'x', 'Drop address' => 'Z', 'E-mail' => 'a@b.example', 'Contact' => 'other']);
        $this->assertSame(['A', '9876500001', 'Pune', 'Goa', 'Z', 'a@b.example'], [$m['name'], $m['phone'], $m['pickup_city'], $m['drop_city'], $m['drop_address'], $m['email']]);
        $this->assertSame('2027-01-15', LeadCapture::date($m['move_date']));
        $this->assertSame(['Which size is it?' => 'x', 'Contact' => 'other'], $m['answers']);
        $this->assertSame('Goa', LeadCapture::map(['Ort' => 'Goa', 'City' => 'Pune'], ['drop_city' => 'ORT'])['drop_city']);
        foreach (['+91-9876500001' => '9876500001', '0091 98765 00001' => '9876500001', 'p:+919876500001' => '9876500001', '+971 50 123 4567' => '+971501234567', '98765 00001 / 98765 00002' => '9876500001', '0000000000' => null, 'call me' => null] as $in => $out) {
            $this->assertSame($out, LeadCapture::phone((string) $in));
        }
        $this->assertNull(LeadCapture::date('tomorrow'));
        $this->assertNull(LeadCapture::date('31/02/2027'));
    }

    public function test_google_ads_checks_the_key_and_marks_tests(): void
    {
        $url = $this->outside($this->connect('google-ads', ['key' => 'long-secret-key']));
        $body = ['lead_id' => 'g1', 'campaign_id' => 555, 'form_id' => 9, 'creative_id' => 0, 'google_key' => 'long-secret-key', 'user_column_data' => [['column_id' => 'FULL_NAME', 'string_value' => 'Meera'], ['column_id' => 'PHONE_NUMBER', 'string_value' => '+919876500001'], ['column_id' => 'CITY', 'string_value' => 'Jaipur'], ['column_id' => 'moving_to', 'column_name' => 'Moving to', 'string_value' => 'Kota']]];
        $this->postJson($url, ['google_key' => 'no'] + $body)->assertUnauthorized();
        $this->postJson($url, $body)->assertOk()->assertExactJson([]);
        $this->postJson($url, $body)->assertOk();
        $this->postJson($url, ['lead_id' => 'test', 'is_test' => true] + $body)->assertOk();
        $this->postJson($url, ['lead_id' => 'test', 'is_test' => true] + $body)->assertOk();
        $this->on($this->admin);
        $lead = Lead::sole();
        $this->assertSame(['Meera', 'Jaipur', 'Kota'], [$lead->name, $lead->pickup_city, $lead->drop_city]);
        $this->assertSame(['added', 'test', 'test'], CapturedLead::orderBy('id')->pluck('result')->all());
        $this->assertSame(['555', null], [CapturedLead::first()->campaign_id, CapturedLead::first()->ad_id]);
    }

    public function test_meta_is_verified_signed_and_fetched(): void
    {
        $c = $this->connect('meta-leads', ['page_id' => '10', 'page_token' => 'page-token', 'app_secret' => 'app-secret', 'verify_token' => 'hello']);
        $url = $this->outside($c);
        $this->get($url.'?hub_mode=subscribe&hub_verify_token=hello&hub_challenge=4711')->assertOk()->assertSee('4711');
        $this->get($url.'?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=4711')->assertForbidden();

        $works = false;
        Http::fake(function ($request) use (&$works) {
            $this->assertStringNotContainsString('page-token', $request->url());
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                ! $works => Http::response(['error' => ['code' => 190, 'message' => 'Expired']], 400),
                $path === '/v27.0/901' => Http::response(['id' => '901', 'ad_id' => '31', 'form_id' => '41', 'field_data' => [['name' => 'full_name', 'values' => ['Tara']], ['name' => 'phone_number', 'values' => ['+919876500001']], ['name' => 'moving_to_which_city?', 'values' => ['Surat']]]]),
                $path === '/v27.0/31' => Http::response(['name' => 'Truck video', 'campaign' => ['id' => '21', 'name' => 'Diwali']]),
                default => Http::response(['error' => ['code' => 100, 'message' => 'No']], 400),
            };
        });
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '10', 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => '901', 'ad_id' => '31', 'form_id' => '41', 'page_id' => '10']], ['field' => 'feed', 'value' => []]]]]]);
        $send = fn (string $secret) => $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
        $send('other')->assertUnauthorized();
        $send('app-secret');
        $this->on($this->admin);
        $row = CapturedLead::sole();
        $this->assertSame('failed', $row->result);
        $this->assertStringContainsString('expired', $row->error);
        $this->assertStringContainsString('expired', $c->fresh()->last_error);

        $works = true;
        $this->post("/captured/{$row->id}/retry")->assertSessionHas('success');
        $row->refresh();
        $this->assertSame(['added', 'Diwali', '21', 'Truck video', 'Facebook / Instagram'], [$row->result, $row->campaign, $row->campaign_id, $row->ad, Lead::sole()->source->name]);
        $this->assertSame('Surat', Lead::sole()->drop_city);
    }

    public function test_indiamart_push_and_pull_do_not_double(): void
    {
        $lead = fn ($id, $phone) => ['UNIQUE_QUERY_ID' => $id, 'QUERY_TYPE' => 'W', 'QUERY_TIME' => '2026-12-24 10:00:00', 'SENDER_NAME' => 'Buyer '.$id, 'SENDER_MOBILE' => $phone, 'SENDER_CITY' => 'Nagpur', 'SENDER_STATE' => 'Maharashtra', 'SUBJECT' => 'House shifting', 'QUERY_MESSAGE' => 'From Nagpur<br>to Pune'];
        $c = $this->connect('india-mart', ['pull_key' => 'pull+key']);
        $url = $this->outside($c);
        $this->postJson($url, ['CODE' => 200, 'STATUS' => 'SUCCESS', 'RESPONSE' => $lead('1', '+91-9876500001')])->assertOk();
        $this->on($this->admin);
        $this->assertSame(['27', "House shifting\nFrom Nagpur\nto Pune"], [Lead::sole()->pickup_state, explode("\nEnquiry", Lead::sole()->requirements)[0]]);

        Http::fakeSequence()->push(['CODE' => 200, 'STATUS' => 'SUCCESS', 'RESPONSE' => [$lead('1', '+91-9876500001'), $lead('2', '+91-9876500002')]])->push(['CODE' => 429, 'STATUS' => 'FAILURE'])->push(['CODE' => 401, 'STATUS' => 'FAILURE'], 401);
        PullIndiaMart::dispatch();
        $this->assertSame(2, Lead::count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'glusr_crm_key=pull%2Bkey') && preg_match('/^\d\d-[A-Z][a-z]{2}-\d{4}\d\d:\d\d:\d\d$/', $r['start_time']));
        PullIndiaMart::dispatch();
        $this->assertNull($c->fresh()->last_error);
        PullIndiaMart::dispatch();
        $this->assertStringContainsString('key', $c->fresh()->last_error);
    }

    public function test_justdial_and_google_sheets(): void
    {
        $c = $this->connect('just-dial');
        $url = $this->outside($c);
        $this->get($url.'?'.http_build_query(['leadid' => 'J1', 'prefix' => 'Mr', 'name' => 'Dev', 'mobile' => '9876500001', 'category' => 'Packers', 'city' => 'Delhi', 'area' => 'Rohini', 'dncmobile' => 1]))->assertOk()->assertSee('RECEIVED');
        $this->get($url)->assertOk();
        $this->on($this->admin);
        $this->assertSame(['Mr Dev', 'Delhi', 'JustDial'], [Lead::sole()->name, Lead::sole()->pickup_city, Lead::sole()->source->name]);

        $c = $this->connect('google-sheets', ['phone' => 'Ring me on', 'campaign' => 'Agency']);
        $url = $this->outside($c);
        $body = ['id' => 'file:0', 'sheet' => 'Leads', 'rows' => [['Customer name' => 'Lila', 'Ring me on' => 9876500002, 'Agency' => 'Hoarding', 'Remark X' => 'Two cats'], ['Customer name' => 'No phone']]];
        $this->postJson($url, $body)->assertOk();
        $this->postJson($url, $body)->assertOk();
        $this->on($this->admin);
        $row = CapturedLead::where('via', 'google-sheets')->orderBy('id')->get();
        $this->assertSame([['added', 'Hoarding', 'Leads'], ['invalid', null, 'Leads']], $row->map(fn ($r) => [$r->result, $r->campaign, $r->form])->all());
        $this->get('/captured/sheet')->assertOk()->assertSee('startPacko');
        $this->on($this->user('manager', 'm@first.test'))->get('/captured/sheet')->assertForbidden();
    }

    public function test_each_connection_can_be_saved_and_listed(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true]), 'mapi.indiamart.com/*' => Http::response(['CODE' => 204, 'STATUS' => 'FAILURE'])]);
        $configs = ['website-form' => ['websites' => 'www.movers.example, https://other.example/page'], 'google-ads' => ['key' => 'long-secret-key', 'source_id' => (string) \App\Models\Source::first()->id], 'india-mart' => ['pull_key' => 'x'], 'just-dial' => [], 'google-sheets' => ['phone' => 'Mobile'],
            'meta-leads' => ['page_id' => '10', 'page_token' => 't', 'app_secret' => 's', 'verify_token' => 'v']];
        foreach ($configs as $key => $config) {
            $this->post("/connections/{$key}", ['active' => true, 'config' => $config])->assertSessionHas('success');
        }
        $this->get('/connections')->assertOk()->assertSee('JustDial');
        $this->assertSame(['https://movers.example', 'https://www.movers.example', 'https://other.example', 'https://www.other.example'], \App\Connections\WebsiteForm::sites(Connection::for('website-form')));
        $this->post('/connections/website-form', ['active' => true, 'config' => ['websites' => "movers.example; script-src *"]])->assertSessionHas('error');
        $this->assertSame([], \App\Connections\WebsiteForm::sites(Connection::for('website-form')));
        $this->post('/connections/google-ads', ['active' => true, 'config' => ['source_id' => '999999']])->assertSessionHasErrors('config.source_id');
    }

    private function form(array $more = []): WebForm
    {
        $this->connect('website-form', ['websites' => 'movers.example']);
        $this->post('/captured/forms', [...WebForm::starter(), ...$more])->assertSessionHas('success');

        return WebForm::sole();
    }

    private function ticket(string $html): string
    {
        preg_match('/name="ticket" value="([^"]+)"/', $html, $m);

        return $m[1];
    }

    public function test_the_website_form_makes_a_lead(): void
    {
        $url = '/f/'.$this->form(['consent' => 'You may call me'])->token;
        $this->outside(Connection::for('website-form'));
        $page = $this->get($url.'?embed=1&from=https://search.example/&page='.urlencode('https://movers.example/pune?utm_campaign=Winter&utm_content=Ad+7&gclid=G1'));
        $page->assertOk()->assertSee('Get a moving quotation')->assertHeaderMissing('X-Frame-Options');
        $this->assertStringContainsString("frame-ancestors https://movers.example https://www.movers.example", $page->headers->get('Content-Security-Policy'));
        $this->assertNull($page->headers->getCookies()[0] ?? null);
        $data = ['ticket' => $this->ticket($page->getContent()), 'name' => 'Isha', 'phone' => '98765 00001', 'pickup_city' => 'Pune', 'drop_city' => 'Goa', 'consent' => '1', 'embed' => '1'];

        $this->post($url, $data)->assertStatus(422)->assertSee('press the button again');
        $this->travel(5)->seconds();
        // time() does not travel, so make the ticket older instead.
        $old = json_decode(decrypt($data['ticket'], false), true);
        $data['ticket'] = encrypt(json_encode(['at' => time() - 60] + $old), false);
        $this->post($url, ['phone' => '123'] + $data)->assertStatus(422)->assertSee('with 10 digits')->assertSee('Isha');
        $this->post($url, ['consent' => ''] + $data)->assertStatus(422)->assertSee('tick this box');
        $this->post($url, $data)->assertRedirect("{$url}?done=1&embed=1");
        $this->post($url, $data)->assertRedirect("{$url}?done=1&embed=1");
        $this->get($url.'?done=1&embed=1')->assertSee('Thank you');
        $this->on($this->admin);
        $row = CapturedLead::sole();
        $this->assertSame(['added', 'Winter', 'Ad 7', 'https://movers.example/pune', 'Google Ads'], [$row->result, $row->campaign, $row->ad, $row->landing_page, Lead::sole()->source->name]);
    }

    public function test_the_website_form_keeps_programs_out_and_stays_unframed_elsewhere(): void
    {
        $form = $this->form();
        $url = '/f/'.$form->token;
        $this->get('/leads')->assertHeader('X-Frame-Options', 'DENY');
        $ticket = fn (array $t = []) => encrypt(json_encode($t + ['form' => $form->id, 'at' => time() - 60, 'id' => uniqid(), 'page' => 'https://movers.example', 'from' => '']), false);
        $data = ['name' => 'Bot', 'phone' => '9876500001'];
        $this->post($url, ['website' => 'x', 'ticket' => $ticket()] + $data)->assertRedirect();
        $this->post($url, ['name' => 'Win http://spam.example', 'ticket' => $ticket()] + $data)->assertRedirect();
        $this->post($url, ['ticket' => 'made up'] + $data)->assertStatus(422);
        $this->post($url, ['ticket' => $ticket(['form' => 0])] + $data)->assertStatus(422);
        $this->post($url, ['ticket' => $ticket(['at' => time() - 90000])] + $data)->assertStatus(422);
        $this->assertSame([0, ['spam', 'spam']], [Lead::count(), CapturedLead::pluck('result')->all()]);
        $this->post('/captured/'.CapturedLead::first()->id.'/retry')->assertSessionHas('success');
        $this->assertSame(1, Lead::count());
        for ($i = 0; $i < 10; $i++) {
            $last = $this->post($url, ['ticket' => 'x']);
        }
        $last->assertStatus(429);

        $this->post("/captured/forms/{$form->id}", [...$form->toArray(), 'fields' => [['key' => 'name', 'label' => 'Name', 'required' => true]]])->assertSessionHasErrors('fields');
        $this->post("/captured/forms/{$form->id}", [...$form->toArray(), 'active' => false])->assertSessionHas('success');
        $this->get($url)->assertNotFound();
        $this->get('/captured/forms')->assertOk();
        $this->on($this->sales)->get('/captured/forms')->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'))->delete("/captured/forms/{$form->id}")->assertNotFound();
        $this->on($this->admin)->delete("/captured/forms/{$form->id}")->assertSessionHas('success');
    }

    public function test_the_ad_report_counts_by_campaign_and_keeps_companies_apart(): void
    {
        $a = LeadCapture::take('google-ads', ['external_id' => '1', 'phone' => '9876500001', 'campaign_id' => '555555']);
        LeadCapture::take('google-ads', ['external_id' => '2', 'phone' => '9876500002', 'campaign_id' => '555555']);
        LeadCapture::take('google-ads', ['external_id' => '3', 'phone' => '9876500002', 'campaign_id' => '666666']);
        $a->lead->update(['value_paise' => 500000, 'owner_id' => $this->admin->id]);
        Leads::reach($a->lead->fresh('stage'), 'booked');
        $this->lead();
        $props = fn (string $q = '') => $this->get('/ad-report'.$q)->assertOk()->viewData('page')['props'];
        $rows = collect($props('?by=campaign')['rows'])->keyBy('id');
        $this->assertSame([2, 1, 500000], [$rows['555555']['total'], $rows['555555']['booked'], $rows['555555']['value']]);
        $this->assertArrayNotHasKey('666666', $rows->all());
        $this->assertSame([3, 1], [$props()['total']['total'], $props()['again']]);
        $this->post('/ad-report/name', ['kind' => 'campaign', 'id' => '555555', 'source_id' => $a->source_id, 'name' => 'Search Pune'])->assertSessionHas('success');
        $this->assertSame('Search Pune', collect($props('?by=campaign')['rows'])->firstWhere('id', '555555')['name']);
        foreach (['ad', 'form', 'page'] as $by) {
            $props("?by={$by}&period=7d&source={$a->source_id}");
        }
        $this->on($this->sales);
        $this->assertSame(2, $props()['total']['total']);
        $this->post('/ad-report/name', ['kind' => 'campaign', 'id' => '555555', 'name' => 'X'])->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'));
        $this->assertSame([0, 0], [$props()['total']['total'], $props()['again']]);
    }
}
