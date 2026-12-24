<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\WaCampaign;
use App\Models\WaRecipient;
use App\Models\WaTemplate;
use App\Services\WhatsApp;
use App\Services\WhatsAppCampaigns;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** WhatsApp campaigns. Managers and admins only. */
class WaCampaignController extends Controller
{
    private const SPEEDS = [10, 20, 40, 60];

    private function row(WaCampaign $c, array $counts): array
    {
        return [...$c->only('id', 'name', 'status', 'note', 'per_minute', 'scheduled_at', 'started_at', 'finished_at', 'created_at'), 'template' => $c->template->alias ?? $c->template->name, 'category' => $c->template->category, 'by' => $c->user?->name,
            'states' => (object) ($counts['states'] ?? []), 'cost' => WhatsAppCampaigns::cost($c, $counts)];
    }

    public function index(): Response
    {
        $list = WaCampaign::with(['template', 'user:id,name'])->latest('id')->paginate(20);
        $counts = WhatsAppCampaigns::counts(collect($list->items())->pluck('id')->all());

        return Inertia::render('Campaigns/Index', ['campaigns' => $this->page($list, fn ($c) => $this->row($c, $counts[$c->id] ?? [])), 'prices' => (object) WhatsAppCampaigns::prices(), 'connected' => WhatsApp::connected()]);
    }

    private function form(?WaCampaign $c = null): Response
    {
        return Inertia::render('Campaigns/Edit', ['campaign' => $c?->only('id', 'name', 'template_id', 'filters', 'per_minute'), 'speeds' => self::SPEEDS,
            'templates' => WaTemplate::where('status', 'APPROVED')->orderBy('alias')->get()->map(fn (WaTemplate $t) => $t->toScreen())]);
    }

    public function create(): Response
    {
        return $this->form();
    }

    public function edit(WaCampaign $campaign): Response|RedirectResponse
    {
        return $campaign->status === 'draft' ? $this->form($campaign) : redirect("/campaigns/{$campaign->id}");
    }

    private function validated(Request $request): array
    {
        $f = 'filters.';

        return $request->validate([
            'name' => 'required|string|max:100', 'template_id' => ['required', $this->own('wa_templates')], 'per_minute' => ['required', Rule::in(self::SPEEDS)], 'filters' => 'array',
            $f.'stages' => 'array|max:50', $f.'stages.*' => ['integer', $this->own('stages')], $f.'sources' => 'array|max:50', $f.'sources.*' => ['integer', $this->own('sources')],
            $f.'owners' => 'array|max:100', $f.'owners.*' => ['integer', $this->own('users')], $f.'sizes' => 'array|max:20', $f.'sizes.*' => 'string|max:30',
            $f.'created_from' => 'nullable|date', $f.'created_to' => 'nullable|date', $f.'move_from' => 'nullable|date', $f.'move_to' => 'nullable|date',
            $f.'city' => 'nullable|string|max:80', $f.'tag' => 'nullable|string|max:30', $f.'quiet_days' => 'nullable|integer|between:0,365',
        ], ['template_id.required' => 'Choose a template.']);
    }

    private function save(WaCampaign $c, array $data): RedirectResponse
    {
        DB::transaction(function () use ($c, $data) {
            $c->fill($data)->save();
            WhatsAppCampaigns::build($c);
        });

        return redirect("/campaigns/{$c->id}");
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save(new WaCampaign(['status' => 'draft', 'user_id' => $request->user()->id, 'filters' => []]), ['filters' => [], ...$this->validated($request)]);
    }

    public function update(Request $request, WaCampaign $campaign): RedirectResponse
    {
        abort_unless($campaign->status === 'draft', 409, 'This campaign has already started.');

        return $this->save($campaign, ['filters' => [], ...$this->validated($request)]);
    }

    public function show(Request $request, WaCampaign $campaign): Response
    {
        $states = ['waiting', 'left_out', 'queued', 'sent', 'delivered', 'read', 'failed'];
        $f = $request->validate(['show' => ['nullable', Rule::in(['answered', ...$states])], 'page' => 'nullable|integer|min:1']);
        $show = $f['show'] ?? null;
        $counts = WhatsAppCampaigns::counts([$campaign->id])[$campaign->id] ?? [];
        $answered = fn ($q) => $q->whereHas('message', fn ($m) => $m->whereExists(fn ($x) => $x->from('wa_messages as a')->whereColumn('a.chat_id', 'wa_messages.chat_id')->whereColumn('a.id', '>', 'wa_messages.id')->where('a.direction', 'in')));
        $q = WaRecipient::where('campaign_id', $campaign->id)->with(['lead:id,number,name', 'message:id,chat_id,status,error,updated_at']);
        match (true) {
            $show === null => null,
            $show === 'answered' => $answered($q),
            in_array($show, ['waiting', 'left_out'], true) => $q->where('status', $show),
            $show === 'failed' => $q->where(fn ($q) => $q->where('status', 'failed')->orWhereHas('message', fn ($m) => $m->where('status', 'failed'))),
            default => $q->whereHas('message', fn ($m) => $m->whereIn('status', $show === 'queued' ? ['queued', 'sending'] : [$show])),
        };

        // The message as one real person on the list gets it.
        $first = WaRecipient::where('campaign_id', $campaign->id)->where('status', '!=', 'left_out')->with('lead')->orderBy('id')->first()?->lead;

        return Inertia::render('Campaigns/Show', [
            'sample' => $first ? ['name' => $first->name, 'text' => $campaign->template()->first()->text($campaign->template()->first()->values($first)['values'])] : null,
            'campaign' => $this->row($campaign->load(['template', 'user:id,name']), $counts), 'message' => $campaign->template->toScreen(), 'filters' => (object) ['show' => $show],
            'answered' => $campaign->started_at ? $answered(WaRecipient::where('campaign_id', $campaign->id))->count() : 0,
            'reasons' => $campaign->recipients()->where('status', 'left_out')->toBase()->selectRaw('reason, count(*) as n')->groupBy('reason')->orderByDesc('n')->limit(20)->get(),
            'recipients' => $this->page($q->orderBy('id')->paginate(50), fn (WaRecipient $r) => [...$r->only('id', 'phone'), 'lead' => $r->lead?->only('id', 'number', 'name'), 'chat_id' => $r->message?->chat_id,
                'state' => $r->message ? ($r->message->status === 'sending' ? 'queued' : $r->message->status) : $r->status, 'reason' => $r->message->error ?? $r->reason, 'at' => $r->message?->updated_at]),
        ]);
    }

    public function start(Request $request, WaCampaign $campaign): RedirectResponse
    {
        $at = $request->validate(['at' => 'nullable|date|after:now|'.self::MOMENT], ['at.after' => 'Choose a time in the future.'])['at'] ?? null;
        WhatsAppCampaigns::start($campaign, $at);
        AuditLog::record($at ? 'planned a WhatsApp campaign' : 'started a WhatsApp campaign', $campaign);

        return back()->with('success', $at ? 'The campaign is planned.' : 'The campaign starts within a minute.');
    }

    public function pause(WaCampaign $campaign): RedirectResponse
    {
        WhatsApp::pause($campaign);

        return back()->with('success', 'The campaign is paused. Nothing more is sent until you continue.');
    }

    public function stop(WaCampaign $campaign): RedirectResponse
    {
        WhatsApp::pause($campaign, null, 'stopped');

        return back()->with('success', 'The campaign has ended.');
    }

    public function retry(WaCampaign $campaign): RedirectResponse
    {
        [$again, $kept] = WhatsAppCampaigns::retry($campaign);

        return back()->with($again ? 'success' : 'error', ($again ? "{$again} failed messages are tried again." : 'Nothing was tried again.').($kept ? " {$kept} are not, because they may have arrived or the customer does not want them." : ''));
    }

    /** Leave one person out, or put them back, before they get the message. */
    public function recipient(WaCampaign $campaign, WaRecipient $recipient): RedirectResponse
    {
        abort_unless($recipient->campaign_id === $campaign->id, 404);
        $by = 'Left out by hand';
        $n = WaRecipient::whereKey($recipient->id)->where('status', 'waiting')->update(['status' => 'left_out', 'reason' => $by])
            ?: WaRecipient::whereKey($recipient->id)->where(['status' => 'left_out', 'reason' => $by])->update(['status' => 'waiting', 'reason' => null]);
        abort_unless($n, 409, 'This cannot be changed any more.');

        return back();
    }

    public function destroy(WaCampaign $campaign): RedirectResponse
    {
        abort_unless($campaign->status === 'draft', 409, 'Only a draft can be deleted. The others stay as a record of what was sent.');
        $campaign->delete();

        return redirect('/campaigns')->with('success', 'Draft deleted.');
    }

    public function prices(Request $request): RedirectResponse
    {
        $data = $request->validate(array_fill_keys(WhatsAppCampaigns::PRICES, 'nullable|numeric|between:0,1000'));
        $company = app(Tenant::class)->company();
        // One message can cost less than a paisa's rounding, so the price is kept for 1,000 messages.
        $company->update(['settings' => [...($company->settings ?? []), 'whatsapp_prices' => array_map(fn ($v) => (int) round($v * 100000), array_filter($data, fn ($v) => $v !== null))]]);

        return back()->with('success', 'Prices saved. They count for campaigns that start from now on.');
    }
}
