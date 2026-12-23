<?php

namespace App\Http\Controllers;

use App\Connections\WebsiteForm;
use App\Models\CapturedLead;
use App\Models\Connection;
use App\Models\CustomField;
use App\Models\WebForm;
use App\Services\LeadCapture;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Throwable;

/**
 * The enquiry form that visitors of the company's website fill in. It has no session, because browsers do not send cookies
 * to a form inside another website. A sealed ticket with the time in it takes the place of Laravel's form protection.
 */
class PublicFormController extends Controller
{
    private const CHOICES = [
        'move_type' => ['home' => 'Home', 'office' => 'Office', 'vehicle' => 'Car or bike', 'storage' => 'Storage', 'other' => 'Something else'],
        'home_size' => ['1 RK' => '1 RK', '1 BHK' => '1 BHK', '2 BHK' => '2 BHK', '3 BHK' => '3 BHK', '4 BHK' => '4 BHK', 'Villa' => 'Villa', 'Few items' => 'Few items', 'Office' => 'Office'],
    ];

    private const TYPES = ['phone' => 'tel', 'alt_phone' => 'tel', 'email' => 'email', 'move_date' => 'date', 'requirements' => 'textarea'];

    /** Nobody fills in the form faster than this. */
    private const SECONDS = 3;

    private function find(Request $request, string $token): WebForm
    {
        $form = WebForm::withoutGlobalScope('company')->where(['token' => $token, 'active' => true])->with('company')->firstOrFail();
        app(Tenant::class)->set($form->company);
        $connection = Connection::for('website-form');
        abort_unless($connection, 404);
        if ($sites = WebsiteForm::sites($connection)) {
            $request->attributes->set('framed_by', $sites);
        }

        return $form;
    }

    public function show(Request $request, string $token): Response
    {
        $form = $this->find($request, $token);
        $page = $request->query('page');
        $page = is_string($page) && preg_match('~^https?://~i', $page) ? $page : $request->fullUrl();
        $from = $request->query('from');

        return $this->render($request, $form, ['done' => $request->boolean('done'), 'ticket' => $this->ticket($form, $page, is_string($from) ? $from : '')]);
    }

    private function ticket(WebForm $form, string $page, string $from): string
    {
        return Crypt::encryptString(json_encode(['form' => $form->id, 'at' => time(), 'id' => Str::random(24), 'page' => mb_substr(mb_scrub($page), 0, 1000), 'from' => mb_substr(mb_scrub($from), 0, 300)]));
    }

    private function render(Request $request, WebForm $form, array $more = [], int $status = 200): Response
    {
        return response()->view('public.form', ['form' => $form, 'company' => $form->company, 'questions' => $this->questions($form), 'embed' => $request->boolean('embed'), 'done' => false,
            'old' => $request->isMethod('POST') ? array_filter($request->except('ticket'), is_scalar(...)) : [], 'problems' => new MessageBag, ...$more], $status)->header('Cache-Control', 'no-store, private');
    }

    /** The questions of this form with their type and choices. The company's own fields are named custom_12. */
    private function questions(WebForm $form): array
    {
        $own = CustomField::where('active', true)->get()->keyBy('id');
        $questions = [];
        foreach ($form->fields as $f) {
            $custom = str_starts_with($f['key'], 'custom_') ? $own->get((int) substr($f['key'], 7)) : null;
            if (str_starts_with($f['key'], 'custom_') && ! $custom) {
                continue; // Removed in Settings.
            }
            $choices = self::CHOICES[$f['key']] ?? match ($custom?->type) {
                'dropdown' => array_combine($custom->options ?? [], $custom->options ?? []), 'yesno' => ['1' => 'Yes', '0' => 'No'], default => null,
            };
            $questions[] = [...$f, 'custom' => $custom?->id, 'choices' => $choices, 'type' => $custom ? (['textarea' => 'textarea', 'number' => 'number', 'date' => 'date'][$custom->type] ?? 'text') : (self::TYPES[$f['key']] ?? 'text')];
        }

        return $questions;
    }

    public function send(Request $request, string $token): Response|RedirectResponse
    {
        $form = $this->find($request, $token);
        try {
            $ticket = json_decode(Crypt::decryptString((string) $request->string('ticket')), true);
        } catch (Throwable) {
            $ticket = null;
        }
        if (! is_array($ticket) || ($ticket['form'] ?? 0) !== $form->id || $ticket['at'] < time() - 86400) {
            return $this->again($request, $form, $this->ticket($form, (string) ($ticket['page'] ?? $request->url()), (string) ($ticket['from'] ?? '')), 'This page was open for a long time. Please press the button again.');
        }
        $values = [];
        $custom = [];
        $rules = [];
        foreach ($this->questions($form) as $q) {
            $rules[$q['key']] = [$q['required'] ? 'required' : 'nullable', ...($q['choices'] ? [\Illuminate\Validation\Rule::in(array_map(strval(...), array_keys($q['choices'])))] : ['string', 'max:'.($q['type'] === 'textarea' ? 3000 : 300)]), ...match ($q['type']) {
                'email' => ['email'], 'date' => ['date'], 'number' => ['numeric'], default => []
            }];
            $value = $request->input($q['key']);
            $q['custom'] ? $custom[$q['custom']] = $value : $values[$q['key']] = $value;
        }
        $sent = ['external_id' => $ticket['id'], ...$this->origin($form, $ticket)];
        $trap = $request->input('website');
        if (filled($trap)) {
            // People do not see this box; programs fill it in. Kept, so a mistake can be put right.
            LeadCapture::take('website-form', [...$sent, ...array_filter($values, is_string(...)), 'spam' => 'A hidden box was filled in, which only programs do.']);

            return $this->thanks($request, $form);
        }
        if ($ticket['at'] > time() - self::SECONDS) {
            return $this->again($request, $form, (string) $request->string('ticket'), 'Please check your details and press the button again.');
        }
        $check = validator($request->all(), $rules, ['required' => 'Please fill this in.', 'email' => 'This email address does not look right.', 'date' => 'Please choose a date.', 'in' => 'Please choose one from the list.', 'max' => 'This is too long.', 'numeric' => 'Please write a number.']);
        $check->after(function ($v) use ($values, $form, $request) {
            if (is_string($values['phone'] ?? null) && $values['phone'] !== '' && ! LeadCapture::phone($values['phone'])) {
                $v->errors()->add('phone', 'Please write the full phone number, with 10 digits.');
            }
            if ($form->consent && ! $request->boolean('consent')) {
                $v->errors()->add('consent', 'Please tick this box.');
            }
        });
        if ($check->fails()) {
            return $this->render($request, $form, ['ticket' => (string) $request->string('ticket'), 'problems' => $check->errors()], 422);
        }
        $answers = $form->consent ? ['Agreed to' => $form->consent] : [];
        $spam = preg_match('~https?://|www\.~i', ($values['name'] ?? '').' '.($values['pickup_city'] ?? '').' '.($values['drop_city'] ?? '')) ? 'There is a web address in the name or city.' : null;
        try {
            LeadCapture::take('website-form', [...$sent, ...$values, 'custom' => $custom, 'answers' => [...$answers, ...$sent['answers']], 'spam' => $spam]);
        } catch (Throwable $e) {
            // When it was kept, staff can try again and the visitor need not know.
            throw_unless(CapturedLead::where(['via' => 'website-form', 'external_id' => $ticket['id']])->exists(), $e);
            report($e);
        }

        return $this->thanks($request, $form);
    }

    private function again(Request $request, WebForm $form, string $ticket, string $message): Response
    {
        return $this->render($request, $form, ['ticket' => $ticket, 'problems' => new MessageBag(['form' => $message])], 422);
    }

    private function thanks(Request $request, WebForm $form): RedirectResponse
    {
        return redirect("/f/{$form->token}?done=1".($request->boolean('embed') ? '&embed=1' : ''), 303);
    }

    /** Which page, campaign and ad brought the visitor, from the address of the page that shows the form. */
    private function origin(WebForm $form, array $ticket): array
    {
        parse_str((string) parse_url($ticket['page'], PHP_URL_QUERY), $q);
        $q = array_filter(LeadCapture::scrub($q), is_string(...));
        $google = array_intersect_key($q, ['gclid' => 1, 'gbraid' => 1, 'wbraid' => 1]);

        return [
            // A visitor who clicked a Google ad counts for Google Ads, also when they used the website form.
            'source' => $google ? 'Google Ads' : 'Website', 'campaign' => $q['utm_campaign'] ?? null, 'ad' => $q['utm_content'] ?? $q['utm_term'] ?? null, 'form' => $form->name, 'form_id' => (string) $form->id,
            'landing_page' => strtok($ticket['page'], '?#'),
            'answers' => array_filter(['Came from' => $ticket['from'], 'Campaign source' => $q['utm_source'] ?? null, 'Campaign type' => $q['utm_medium'] ?? null, 'Google click' => reset($google) ?: null, 'Facebook click' => $q['fbclid'] ?? null]),
        ];
    }
}
