<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\RateCard;
use App\Models\TaxRule;
use App\Models\WaChat;
use App\Models\WaTemplate;
use App\Services\Automations;
use App\Services\Billing;
use App\Services\Numbers;
use App\Services\Pdf;
use App\Services\QuoteCalculator;
use App\Services\WhatsApp;
use App\Support\India;
use App\Support\Seller;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class QuotationController extends Controller
{
    /** Shared with invoices: who is billed, and the priced lines. */
    public static function documentRules(): array
    {
        return [
            'issue_date' => 'required|date|'.self::DAY, 'customer_name' => 'required|string|max:120', 'customer_phone' => 'nullable|string|max:20', 'customer_email' => 'nullable|email|max:255',
            'customer_address' => 'nullable|string|max:500', 'customer_gstin' => ['nullable', 'regex:'.India::GSTIN], 'place_of_supply' => ['required', Rule::in(array_keys(India::STATES))],
            'discount_paise' => 'required|integer|min:0|max:99999999999', 'terms' => 'nullable|string|max:8000',
            'lines' => 'required|array|min:1|max:60', 'lines.*.description' => 'required|string|max:300', 'lines.*.qty' => 'required|numeric|decimal:0,2|between:0.01,999999',
            'lines.*.unit' => 'nullable|string|max:20', 'lines.*.rate_paise' => 'required|integer|min:0|max:9999999999', 'lines.*.tax_rule_id' => 'required|integer',
        ];
    }

    public const MESSAGES = ['customer_gstin.regex' => 'This GSTIN does not look right. It has 15 letters and digits.', 'lines.required' => 'Add at least one line.', 'lines.*.qty.decimal' => 'Use at most two digits after the point in a quantity.',
        'lines.*.description.required' => 'Every line needs a description.', 'lines.*.tax_rule_id.required' => 'Choose a tax rule for every line.',
        'valid_until.after_or_equal' => 'This cannot be before the quotation date.', 'due_date.after_or_equal' => 'This cannot be before the invoice date.'];

    public static function taxRules(): array
    {
        return TaxRule::validOn(today()->toDateString())->orderBy('name')->get(['id', 'name', 'sac', 'rate', 'mode', 'confirmed'])->toArray();
    }

    /** Rate cards to choose from in the price calculator. The prices themselves stay on the server. */
    private static function cards(): array
    {
        return RateCard::where('active', true)->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'vehicles' => array_map(fn ($v) => ['name' => $v['name'], 'cft' => $v['cft']], $c->vehicles)])->all();
    }

    private function rules(): array
    {
        return [...self::documentRules(), 'valid_until' => 'required|date|after_or_equal:issue_date|'.self::DAY, 'moving_from' => 'nullable|string|max:400', 'moving_to' => 'nullable|string|max:400',
            'move_date' => 'nullable|date|'.self::DAY, 'total_cft' => 'nullable|numeric|between:0,99999', 'advance_paise' => 'nullable|integer|min:0|max:99999999999',
            'notes' => 'nullable|string|max:3000', 'survey_id' => ['nullable', $this->own('surveys')], 'branch_id' => ['nullable', $this->own('branches')]];
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(['draft', 'sent', 'accepted', 'rejected', 'superseded', 'expired'])]]);
        $page = $this->visible(Quotation::query())->has('lead')->with('lead:id,name,owner_id')
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('customer_name', 'like', $this->like($v))->orWhere('number', 'like', $this->like($v))))
            ->when($f['status'] ?? null, fn ($q, $v) => $v === 'expired'
                ? $q->whereIn('status', ['draft', 'sent'])->where('valid_until', '<', today()) : $q->where('status', $v)->when(in_array($v, ['draft', 'sent'], true), fn ($q) => $q->where('valid_until', '>=', today())))
            ->latest('id')->paginate(25);

        return Inertia::render('Quotations/Index', ['filters' => (object) $f, 'quotations' => $this->page($page, fn ($q) => [
            ...$q->only('id', 'lead_id', 'customer_name', 'status', 'issue_date', 'valid_until', 'total_paise', 'viewed_at'), 'label' => $q->label(), 'expired' => $q->isExpired()])]);
    }

    public function create(Lead $lead): Response
    {
        $this->allow($lead);
        $company = app(Tenant::class)->company();
        $survey = $lead->surveys()->where('total_cft', '>', 0)->withSum('items as declared', 'declared_value_paise')->latest('id')->first();

        return Inertia::render('Quotations/Edit', [
            'lead' => $lead->only('id', 'number', 'name', 'phone'), 'taxRules' => self::taxRules(), 'survey' => $survey?->only('id', 'total_cft', 'declared'),
            'cards' => self::cards(),
            'stairFloors' => (int) collect(['pickup', 'drop'])->sum(fn ($e) => $lead->{$e.'_lift'} === false ? max(0, (int) $lead->{$e.'_floor'}) : 0),
            'quotation' => [
                'issue_date' => today()->toDateString(), 'valid_until' => today()->addDays((int) $company->setting('quotation_valid_days'))->toDateString(),
                'customer_name' => $lead->name, 'customer_phone' => $lead->phone, 'customer_email' => $lead->email, 'customer_address' => $lead->address('pickup'), 'customer_gstin' => '',
                // For a customer without GSTIN, tax follows the place where the goods are handed over.
                'place_of_supply' => $lead->pickup_state ?? Seller::of($lead->branch_id ? Branch::find($lead->branch_id) : null)['state_code'] ?? '07', 'branch_id' => $lead->branch_id,
                'moving_from' => $lead->address('pickup'), 'moving_to' => $lead->address('drop'), 'move_date' => $lead->move_date?->toDateString(), 'total_cft' => $survey->total_cft ?? 0,
                'survey_id' => $survey?->id, 'discount_paise' => 0, 'advance_paise' => 0, 'terms' => $company->setting('quotation_terms'), 'notes' => '', 'lines' => [],
            ],
        ]);
    }

    /** Lock the quotation and look at its status again, so that two people cannot act on it at once. */
    private function locked(Quotation $quotation, array $statuses, string $message): Quotation
    {
        Lead::lockForUpdate()->findOrFail($quotation->lead_id);
        $quotation = Quotation::lockForUpdate()->findOrFail($quotation->id);
        abort_unless(in_array($quotation->status, $statuses, true), 409, $message);

        return $quotation;
    }

    private function save(Quotation $quotation, array $data): Quotation
    {
        return DB::transaction(function () use ($quotation, $data) {
            if ($quotation->exists) {
                $quotation = $this->locked($quotation, ['draft'], 'Only a draft can be changed. Make a new version instead.');
            }
            $lines = Billing::withTax($data['lines'], $data['issue_date']);
            $discount = $data['discount_paise'];
            unset($data['lines'], $data['discount_paise']);
            $data['advance_paise'] ??= 0;
            $data['total_cft'] ??= 0;
            if (! $quotation->exists) {
                $quotation->number = Numbers::next('quotation', new \DateTimeImmutable($data['issue_date']));
                $quotation->created_by = auth()->id();
            }
            $quotation->fill($data)->save();
            $quotation->setLines($lines, $discount);
            if ($quotation->advance_paise > $quotation->total_paise) {
                throw ValidationException::withMessages(['advance_paise' => 'The advance cannot be more than the total of '.India::money($quotation->total_paise).'.']);
            }

            return $quotation;
        });
    }

    public function store(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $quotation = $this->save(new Quotation(['lead_id' => $lead->id]), $request->validate($this->rules(), self::MESSAGES));
        $lead->log('quotation', "Quotation {$quotation->label()} made for ".India::money($quotation->total_paise));

        return redirect("/quotations/{$quotation->id}")->with('success', "Quotation {$quotation->label()} saved.");
    }

    public function show(Quotation $quotation): Response
    {
        $lead = $this->allow($quotation->lead);
        $company = app(Tenant::class)->company();

        return Inertia::render('Quotations/Edit', [
            'lead' => $lead->only('id', 'number', 'name', 'phone'), 'taxRules' => self::taxRules(),
            'quotation' => [...$quotation->load('lines')->toArray(), 'label' => $quotation->label(), 'expired' => $quotation->isExpired(), 'has_link' => (bool) $quotation->token_hash],
            'jobId' => $quotation->status === 'accepted' ? $lead->moves()->where('quotation_id', $quotation->id)->value('id') : null,
            'survey' => null, 'stairFloors' => 0, 'cards' => self::cards(), 'whatsapp' => in_array($quotation->status, ['draft', 'sent'], true) ? self::byWhatsApp($quotation, $lead) : null,
            'message' => "Hello {$quotation->customer_name}, here is your moving quotation from {$company->name}. You can read it and accept it here: ",
        ]);
    }

    public function update(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->allow($quotation->lead);
        abort_unless($quotation->status === 'draft', 409, 'Only a draft can be changed. Make a new version instead.');
        $this->save($quotation, $request->validate($this->rules(), self::MESSAGES));

        return back()->with('success', 'Quotation saved.');
    }

    public function destroy(Quotation $quotation): RedirectResponse
    {
        $lead = $this->allow($quotation->lead);
        DB::transaction(function () use ($quotation) {
            $quotation = $this->locked($quotation, ['draft'], 'Only a draft can be deleted.');
            $quotation->lines()->delete();
            $quotation->delete();
        });

        return redirect("/leads/{$lead->id}?tab=quotes")->with('success', 'Draft deleted.');
    }

    /** Copy into a new version; the customer's old link stops working. */
    public function revise(Quotation $quotation): RedirectResponse
    {
        $this->allow($quotation->lead);
        $copy = DB::transaction(function () use ($quotation) {
            $company = app(Tenant::class)->company();
            $quotation = $this->locked($quotation, ['draft', 'sent', 'rejected', 'superseded'], 'An accepted quotation cannot be changed.');
            $versions = fn () => Quotation::where('number', $quotation->number)->whereKeyNot($quotation->id);
            abort_if($versions()->where('status', 'accepted')->exists(), 409, 'Another version of this quotation is accepted, so it cannot be changed.');
            // Pressed twice: the new version is already there.
            if ($quotation->status === 'superseded' && $draft = $versions()->where('status', 'draft')->where('version', '>', $quotation->version)->latest('version')->first()) {
                return $draft;
            }
            $versions()->where('status', 'sent')->update(['status' => 'superseded', 'token_hash' => null]);
            $copy = $quotation->replicate(['token_hash', 'sent_at', 'viewed_at', 'decided_at', 'decided_by', 'decided_ip']);
            $copy->fill(['status' => 'draft', 'version' => Quotation::where('number', $quotation->number)->max('version') + 1, 'created_by' => auth()->id(),
                'issue_date' => today(), 'valid_until' => today()->addDays((int) $company->setting('quotation_valid_days'))])->save();
            foreach ($quotation->lines as $line) {
                $line->replicate()->fill(['document_id' => $copy->id])->save();
            }
            $quotation->update(['status' => 'superseded', 'token_hash' => null]);

            return $copy;
        });

        return redirect("/quotations/{$copy->id}")->with('success', "New version {$copy->label()} started.");
    }

    public function calculate(Request $request): JsonResponse
    {
        return response()->json(QuoteCalculator::suggest($request->validate(['cft' => 'required|numeric|between:0,99999', 'km' => 'required|numeric|between:0,9999',
            'stair_floors' => 'required|integer|between:0,200', 'cars' => 'required|integer|between:0,20', 'bikes' => 'required|integer|between:0,20', 'declared_value' => 'required|numeric|min:0',
            'card_id' => 'nullable|integer', 'vehicle' => 'nullable|integer|between:0,50', 'trips' => 'nullable|integer|between:1,20', 'workers' => 'nullable|integer|between:0,100', 'days' => 'nullable|integer|between:1,30'])));
    }

    /** Create the customer's private link. Only its hash is stored, so it is shown once. */
    public function link(Quotation $quotation): RedirectResponse
    {
        $lead = $this->allow($quotation->lead);

        return back()->with('link', DB::transaction(fn () => $this->newLink($quotation, $lead, 'Customer link made for quotation')));
    }

    private function newLink(Quotation $quotation, Lead $lead, string $log): string
    {
        $token = Str::random(48);
        $quotation = $this->locked($quotation, ['draft', 'sent'], 'This quotation is closed or past its valid date.');
        abort_if($quotation->isExpired(), 409, 'This quotation is closed or past its valid date.');
        $quotation->update(['token_hash' => hash('sha256', $token), 'status' => 'sent', 'sent_at' => now()]);
        $lead->log('quotation', "{$log} {$quotation->label()}");
        Automations::fire('quotation_sent', $lead, ['key' => "quotation:{$quotation->id}"]);

        return route('quote.public', $token);
    }

    /** The WhatsApp template quotation_link gets these values, in this order. */
    private static function templateValues(Quotation $quotation, string $link): array
    {
        return [WaTemplate::firstName($quotation->customer_name) ?: $quotation->customer_name, $quotation->label(), India::money($quotation->total_paise), $link];
    }

    /** How this quotation can go out from the company's own WhatsApp: as free text, as the template quotation_link, or not at all and why. Null when WhatsApp is not connected. */
    private static function byWhatsApp(Quotation $quotation, Lead $lead): ?array
    {
        if (! WhatsApp::connected()) {
            return null;
        }
        $chat = WhatsApp::chat($lead);
        $phone = $chat ? $chat->phone : WhatsApp::phone($lead->phone);
        $mine = $chat && WaChat::visibleTo(auth()->user())->whereKey($chat->id)->exists();
        $problem = match (true) {
            ! $chat && ! $phone => 'The phone number of this lead does not work for WhatsApp. Correct it on the lead first.',
            $chat && ! $mine => 'Another lead with the same phone number already has this WhatsApp chat, and it belongs to someone else in your team. Ask a manager to join the two.',
            default => WhatsApp::blocked($chat ?? new WaChat(['phone' => $phone]), $lead),
        };
        $free = ! $problem && $chat?->open();
        $template = $problem || $free ? null : WaTemplate::named('quotation_link');
        $filled = $template && ! $template->problem() ? $template->values($lead, self::templateValues($quotation, '[private link]')) : null;

        return ['to' => $phone ? '+'.$phone : null, 'chat' => $mine ? $chat->id : null, 'problem' => $problem, 'free' => $free, 'template' => $filled && ! $filled['missing'] ? $template->text($filled['values']) : null];
    }

    /** Send the private link from the company's own WhatsApp, so that the message and the answer stay in the inbox. */
    public function whatsapp(Request $request, Quotation $quotation): RedirectResponse
    {
        $lead = $this->allow($quotation->lead);
        $body = $request->validate(['body' => 'nullable|string|max:3000'])['body'] ?? null;
        $way = self::byWhatsApp($quotation, $lead);
        if (! $way || $way['problem']) {
            throw ValidationException::withMessages(['body' => $way['problem'] ?? 'WhatsApp is not connected yet. An admin can connect it on the Connections page.']);
        }
        $again = (bool) $quotation->token_hash;
        // When WhatsApp refuses, everything is taken back and the link that the customer has keeps working.
        DB::transaction(function () use ($quotation, $lead, $body) {
            $link = $this->newLink($quotation, $lead, 'Sent by WhatsApp: quotation');
            if ($body === null) {
                WhatsApp::sendTemplate($lead, WaTemplate::named('quotation_link'), self::templateValues($quotation, $link));
            } else {
                $chat = WhatsApp::chat($lead, true);
                WhatsApp::text($chat, trim($body)."\n\n".$link);
                InboxController::takeOver($chat);
            }
            AuditLog::record('sent a WhatsApp message', $lead);
        });

        return back()->with('success', 'The quotation is on its way by WhatsApp.'.($again ? ' The earlier link has stopped working.' : ''));
    }

    public function accept(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->allow($quotation->lead);
        $move = Billing::accept($quotation, $request->user()->name.' (staff, customer confirmed)', $request->ip());

        return redirect("/jobs/{$move->id}")->with('success', "Accepted. Job {$move->number} is ready.");
    }

    public function reject(Quotation $quotation): RedirectResponse
    {
        $lead = $this->allow($quotation->lead);
        DB::transaction(function () use ($quotation, $lead) {
            $quotation = $this->locked($quotation, ['draft', 'sent'], 'This quotation is already closed.');
            $quotation->update(['status' => 'rejected', 'decided_at' => now(), 'decided_by' => auth()->user()->name, 'token_hash' => null]);
            $lead->log('quotation', "Quotation {$quotation->label()} marked as rejected");
        });

        return back();
    }

    public function pdf(Quotation $quotation): HttpResponse
    {
        $this->allow($quotation->lead);

        return self::render($quotation);
    }

    public static function render(Quotation $quotation): HttpResponse
    {
        return Pdf::response('pdf.quotation', ['doc' => $quotation->load('lines'), 'title' => 'Quotation '.$quotation->label(), 'watermark' => $quotation->status === 'draft' ? 'DRAFT' : null]);
    }
}
