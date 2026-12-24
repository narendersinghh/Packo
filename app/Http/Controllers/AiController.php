<?php

namespace App\Http\Controllers;

use App\Models\AiAgent;
use App\Models\AiCall;
use App\Models\AiTurn;
use App\Models\Bot;
use App\Models\Connection;
use App\Services\Ai;
use App\Services\Handover;
use App\Services\ReplyGuard;
use App\Services\WhatsApp;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AiController extends Controller
{
    public function agent(): Response
    {
        $agent = AiAgent::current();

        return Inertia::render('Ai/Agent', [
            'agent' => $agent->only('active', 'mode', 'hours', 'days', 'opens', 'closes', 'max_replies') + ['facts' => $agent->facts ?? '', 'handover_text' => $agent->handover_text ?? ''],
            'standard' => ['handover' => AiAgent::HANDOVER, 'introduction' => $agent->introduction()],
            'problem' => Ai::problem(), 'whatsapp' => WhatsApp::connected(), 'waiting' => AiTurn::where('status', 'waiting')->whereHas('chat', fn ($q) => $q->where('mode', 'ai'))->count(),
            'flow' => Bot::where(['active' => true, 'starts' => 'new_chat'])->first(['id', 'name']),
        ]);
    }

    public function saveAgent(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'active' => 'required|boolean', 'mode' => ['required', Rule::in(['suggest', 'auto'])], 'hours' => ['required', Rule::in(['always', 'open', 'closed'])],
            'days' => 'array|max:7', 'days.*' => 'integer|between:1,7|distinct', 'opens' => 'required|date_format:H:i', 'closes' => 'required|date_format:H:i|after:opens',
            'max_replies' => 'required|integer|between:1,50', 'facts' => 'nullable|string|max:12000', 'handover_text' => ['nullable', 'string', 'max:300', function ($name, $value, $fail) {
                if (in_array(ReplyGuard::stops($value), ['price', 'booking'], true)) {
                    $fail('This sentence must not mention a price or promise anything.');
                }
            }],
        ], ['closes.after' => 'Closing time must be later than opening time.']);
        AiAgent::updateOrCreate(['company_id' => app(Tenant::class)->id()], $data);

        return back()->with('success', $data['active'] ? 'Saved. The AI agent is on.' : 'Saved. The AI agent is off.');
    }

    public function log(Request $request): Response
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(['sent', 'waiting', 'handed', 'dismissed', 'failed'])]]);
        $page = AiTurn::with(['chat:id,name,phone,lead_id', 'lead:id,name', 'message:id,type,body', 'decider:id,name'])->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->latest('id')->paginate(25);

        return Inertia::render('Ai/Log', ['filters' => (object) $f, 'turns' => $this->page($page, fn ($t) => [...$t->only('id', 'status', 'reply', 'saved', 'note', 'stopped_reply', 'created_at'),
            'who' => $t->lead->name ?? $t->chat?->name ?? $t->chat?->phone, 'lead_id' => $t->lead_id, 'message' => $t->message?->body ?? '('.($t->message->type ?? 'removed').')',
            'reason' => $t->reason ? (Handover::REASONS[$t->reason] ?? $t->reason) : null, 'by' => $t->decider?->name])]);
    }

    public function usage(Request $request): Response
    {
        $f = $request->validate(['month' => 'nullable|date_format:Y-m']);
        $month = Carbon::createFromFormat('!Y-m', $f['month'] ?? now()->format('Y-m'));
        $calls = fn () => AiCall::whereBetween('created_at', [$month, $month->copy()->endOfMonth()]);
        $sum = fn (string $by) => $calls()->toBase()->groupBy($by)->select($by, DB::raw('count(*) as n'), DB::raw('sum(cost_micros) as cost'))->orderByDesc('cost')->get();
        $c = Connection::for('claude');
        $terms = $c ? Ai::terms($c) : null;

        return Inertia::render('Ai/Usage', [
            'filters' => ['month' => $month->format('Y-m')], 'problem' => Ai::problem(),
            'model' => $c ? (Ai::MODELS[$c->get('model')]['label'] ?? null) : null, 'rate' => $terms['rate'] ?? null, 'limit' => $terms['limit'] ?? null,
            'spent' => (int) $calls()->sum('cost_micros'),
            'features' => $sum('feature')->map(fn ($r) => ['label' => Ai::FEATURES[$r->feature] ?? $r->feature, 'n' => (int) $r->n, 'cost' => (int) $r->cost]),
            'people' => $sum('user_id')->map(fn ($r) => ['id' => $r->user_id, 'n' => (int) $r->n, 'cost' => (int) $r->cost]),
            'calls' => $this->page($calls()->with('user:id,name')->latest('id')->paginate(25), fn ($x) => [...$x->only('id', 'lead_id', 'model', 'status', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cost_micros', 'error', 'created_at'),
                'feature' => Ai::FEATURES[$x->feature] ?? $x->feature, 'user' => $x->user?->name]),
        ]);
    }
}
