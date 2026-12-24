<?php

namespace Practice;

use App\Models\Company;
use App\Models\Connection;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Services\WhatsApp;
use App\Services\WhatsAppTemplates;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PracticeController
{
    private const LEADS = ['meta-leads' => 'Facebook ad', 'google-ads' => 'Google ad', 'india-mart' => 'IndiaMART', 'just-dial' => 'JustDial', 'google-sheets' => 'Google Sheet'];

    public function show(Request $request): View
    {
        $phone = preg_replace('/\D/', '', (string) $request->query('phone', '9000099001'));
        $chat = WaChat::where('phone', WhatsApp::phone($phone))->first();

        return view('practice::show', ['ready' => (bool) Connection::for('whats-app'), 'phone' => $phone, 'name' => $chat->name ?? 'Kavita Rao', 'sources' => self::LEADS, 'mails' => Mailbox::all(),
            'messages' => $chat ? WaMessage::where('chat_id', $chat->id)->latest('id')->whereNotIn('status', ['queued', 'sending', 'failed'])->limit(30)->get() : collect()]);
    }

    /** Fill in pretend keys for every service that has none yet. */
    public function connect(): RedirectResponse
    {
        $word = fn () => Str::random(24);
        $all = [
            'whats-app' => ['token' => $word(), 'phone_id' => '1001', 'business_id' => '2001', 'app_secret' => $word(), 'verify_token' => 'practice'],
            'razorpay' => ['mode' => 'live', 'key_id' => 'rzp_live_practice', 'key_secret' => $word(), 'webhook_secret' => $word()],
            'email' => ['host' => 'practice.example', 'port' => '587', 'username' => 'office@demo.example', 'password' => $word(), 'from_email' => 'office@demo.example'],
            'claude' => ['key' => 'practice', 'model' => 'claude-opus-5-6', 'limit' => '2000', 'rate' => '90'],
            'meta-leads' => ['page_id' => '3001', 'page_token' => $word(), 'app_secret' => $word(), 'verify_token' => 'practice'],
            'google-ads' => ['key' => $word()], 'india-mart' => [], 'just-dial' => [], 'google-sheets' => [], 'website-form' => [],
        ];
        foreach ($all as $provider => $config) {
            $c = Connection::firstOrNew(['provider' => $provider]);
            if (! $c->exists || ! $c->active) {
                $c->fill(['config' => $config, 'active' => true])->save();
                $c->provider()->check($c);
                $c->worked();
            }
        }
        WhatsAppTemplates::sync(Connection::for('whats-app'));

        return back()->with('success', 'All practice accounts are connected.');
    }

    public function whatsapp(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60', 'phone' => 'required|digits:10', 'text' => 'nullable|string|max:1000', 'photo' => 'nullable|boolean']);
        $m = $request->boolean('photo') ? ['type' => 'image', 'image' => ['id' => '77'.random_int(1000000, 9999999), 'mime_type' => 'image/png', 'caption' => $data['text'] ?? null]] : ['type' => 'text', 'text' => ['body' => ($data['text'] ?? '') ?: 'Hello']];
        // A tap on a button of the bot arrives with the id of that button.
        if (str_contains((string) $request->input('button'), '|')) {
            [$id, $title] = explode('|', (string) $request->input('button'), 2);
            $m = ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]];
            // Buttons of templates come back in another shape.
            $m = $id === 'template' ? ['type' => 'button', 'button' => ['payload' => $title, 'text' => $title]] : $m;
        }
        Hook::whatsApp(['contacts' => [['wa_id' => '91'.$data['phone'], 'profile' => ['name' => $data['name']]]], 'messages' => [['from' => '91'.$data['phone'], 'id' => 'wamid.IN'.Str::random(24), 'timestamp' => (string) now()->timestamp, ...$m]]]);
        // Time for the background worker to answer.
        $last = WaMessage::max('id');
        for ($i = 0; $i < 12 && ! WaMessage::where('id', '>', $last ?? 0)->where('direction', 'out')->exists(); $i++) {
            usleep(500000);
        }
        sleep(1);

        return redirect('/practice?phone='.$data['phone'].'#whatsapp');
    }

    public function lead(Request $request): RedirectResponse
    {
        $from = $request->input('from');
        abort_unless(isset(self::LEADS[$from]), 422);
        $name = collect(['Farhan Ali', 'Lakshmi Menon', 'Gurpreet Kaur', 'Joseph Thomas', 'Ritu Sharma', 'Arjun Patil'])->random();
        $phone = '90000'.random_int(20000, 89999);
        $id = (string) random_int(100000000, 999999999);
        $today = now()->format('Y-m-d H:i:s');
        if ($from === 'meta-leads') {
            Cache::put("practice:lead:{$id}", ['id' => $id, 'created_time' => now()->toIso8601String(), 'ad_id' => '4001', 'form_id' => '6001', 'field_data' => [
                ['name' => 'full_name', 'values' => [$name]], ['name' => 'phone_number', 'values' => ['+91'.$phone]], ['name' => 'moving_from_city', 'values' => ['Gurugram']], ['name' => 'moving_to_city', 'values' => ['Pune']]]], 3600);
        }
        Hook::send($from, match ($from) {
            'meta-leads' => ['object' => 'page', 'entry' => [['id' => '3001', 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => $id, 'ad_id' => '4001', 'form_id' => '6001', 'page_id' => '3001']]]]]],
            'google-ads' => ['lead_id' => $id, 'campaign_id' => 7001, 'form_id' => 7002, 'google_key' => Connection::for('google-ads')?->get('key'), 'is_test' => false, 'user_column_data' => [
                ['column_id' => 'FULL_NAME', 'string_value' => $name], ['column_id' => 'PHONE_NUMBER', 'string_value' => '+91'.$phone], ['column_id' => 'CITY', 'string_value' => 'Noida'], ['column_id' => 'DESTINATION_CITY', 'string_value' => 'Jaipur']]],
            'india-mart' => ['CODE' => 200, 'STATUS' => 'SUCCESS', 'RESPONSE' => ['UNIQUE_QUERY_ID' => $id, 'QUERY_TYPE' => 'W', 'QUERY_TIME' => $today, 'SENDER_NAME' => $name, 'SENDER_MOBILE' => '+91-'.$phone, 'SENDER_CITY' => 'New Delhi', 'SENDER_STATE' => 'Delhi',
                'SUBJECT' => 'Requirement for Household Shifting Service', 'QUERY_PRODUCT_NAME' => 'Household Shifting Service', 'QUERY_MESSAGE' => 'I want to shift my 2 BHK home.<br>Please call.', 'QUERY_MCAT_NAME' => 'Packers and Movers', 'CALL_DURATION' => '0']],
            'just-dial' => ['leadid' => 'JD'.$id, 'leadtype' => 'category', 'prefix' => 'Mr', 'name' => $name, 'mobile' => $phone, 'date' => now()->toDateString(), 'category' => 'Packers And Movers', 'city' => 'Mumbai', 'area' => 'Andheri East', 'time' => now()->format('H:i:s'), 'dncmobile' => '0', 'dncphone' => '0'],
            'google-sheets' => ['id' => 'practice:'.$id, 'sheet' => 'Enquiries', 'rows' => [['Name' => $name, 'Mobile' => $phone, 'From city' => 'Bengaluru', 'To city' => 'Chennai', 'Notes' => 'Has a piano']]],
        });

        return redirect('/practice#leads')->with('success', "{$name} sent an enquiry from ".self::LEADS[$from].'. It appears on Captured leads in a few seconds.');
    }

    public function mail(string $id): View
    {
        return view('practice::mail', ['m' => json_decode(Storage::disk('local')->get("practice/mail/{$id}.json") ?? abort(404), true)]);
    }

    public function file(string $id, int $file): Response
    {
        $m = json_decode(Storage::disk('local')->get("practice/mail/{$id}.json") ?? abort(404), true);

        return Storage::disk('local')->response("practice/mail/{$id}.{$file}", $m['files'][$file]['name'], ['Content-Type' => $m['files'][$file]['type']]);
    }

    public function pay(string $id): View
    {
        return view('practice::pay', ['link' => Cache::get("practice:pay:{$id}") ?? abort(404)]);
    }

    public function paid(Request $request, string $id): RedirectResponse
    {
        $link = Cache::get("practice:pay:{$id}") ?? abort(404);
        app(Tenant::class)->set(Company::findOrFail($link['company']));
        if ($link['status'] !== 'created') {
            return back();
        }
        $good = $request->input('do') === 'pay';
        $payment = ['id' => 'pay_'.Str::random(14), 'order_id' => $link['order_id'] ?? 'order_'.Str::random(14), 'amount' => $link['amount'], 'currency' => 'INR', 'status' => $good ? 'captured' : 'failed', 'captured' => $good, 'method' => 'upi',
            'error_description' => $good ? null : 'The bank refused the payment', 'created_at' => now()->timestamp];
        $link['order_id'] = $payment['order_id'];
        if ($good) {
            $link = [...$link, 'status' => 'paid', 'amount_paid' => $link['amount'], 'payments' => [['payment_id' => $payment['id'], 'amount' => $payment['amount'], 'status' => 'captured', 'method' => 'upi', 'created_at' => $payment['created_at']]]];
        }
        Cache::forever("practice:pay:{$id}", $link);
        Hook::send('razorpay', ['event' => $good ? 'payment_link.paid' : 'payment.failed', 'payload' => [
            'payment_link' => ['entity' => array_intersect_key($link, array_flip(['id', 'order_id', 'reference_id', 'status', 'amount', 'amount_paid']))], 'payment' => ['entity' => $payment]]]);

        return back()->with($good ? 'success' : 'error', $good ? 'Paid.' : 'The bank refused the payment. Try again.');
    }
}
