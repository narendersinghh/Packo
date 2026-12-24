<?php

namespace App\Http\Controllers;

use App\Jobs\MarkWhatsAppRead;
use App\Models\AiAgent;
use App\Models\AiTurn;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Source;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Models\WaReply;
use App\Models\WaTemplate;
use App\Services\Ai;
use App\Services\Handover;
use App\Services\Leads;
use App\Services\WhatsApp;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The shared WhatsApp inbox. */
class InboxController extends Controller
{
    private const PAGE = 40;

    /** Stop unless this person may read the chat. */
    private function mine(WaChat $chat): WaChat
    {
        abort_unless(WaChat::visibleTo(auth()->user())->whereKey($chat->id)->exists(), 403);

        return $chat;
    }

    private function chats(): Builder
    {
        return WaChat::visibleTo(auth()->user());
    }

    public function index(Request $request, ?WaChat $chat = null): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'show' => ['nullable', Rule::in(['all', 'unread', 'mine'])], 'page' => 'nullable|integer|min:1']);
        if ($chat?->exists) {
            $this->mine($chat);
        }

        return Inertia::render('Inbox/Index', [
            'filters' => (object) array_diff_key($f, ['page' => 1]),
            'connected' => fn () => WhatsApp::connected(),
            'pulse' => fn () => WhatsApp::pulse(),
            'chats' => fn () => $this->list($f),
            'unread' => fn () => $this->chats()->where('unread', '>', 0)->count(),
            'chat' => fn () => $chat?->exists ? self::conversation($chat) : null,
            'replies' => fn () => WaReply::orderBy('title')->get(['id', 'title', 'body']),
        ]);
    }

    private function list(array $f): array
    {
        $me = auth()->id();
        $q = $this->chats();
        if ($term = trim($f['q'] ?? '')) {
            $digits = preg_replace('/\D/', '', $term);
            $q->where(fn ($q) => $q->where('name', 'like', $this->like($term))->orWhereIn('lead_id', Lead::where('name', 'like', $this->like($term))->select('id'))
                ->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('phone', 'like', "%{$digits}%")));
        } else {
            // Chats that hold only a campaign message stay out of the way until the customer answers.
            $q->whereNotNull('last_message_at');
        }
        match ($f['show'] ?? 'all') {
            'unread' => $q->where('unread', '>', 0),
            'mine' => $q->where(fn ($q) => $q->where('assignee_id', $me)->orWhere(fn ($q) => $q->whereNull('assignee_id')->whereIn('lead_id', Lead::where('owner_id', $me)->select('id')))),
            default => null,
        };

        return $this->page($q->with(['lead:id,name,owner_id', 'assignee:id,name'])->orderByDesc('last_message_at')->orderByDesc('id')->paginate(30), fn (WaChat $c) => [
            ...$c->only('id', 'phone', 'mode', 'unread', 'last_text', 'last_message_at'), 'name' => $c->lead?->name ?? $c->name ?? ($c->phone ? '+'.$c->phone : 'Hidden number'), 'person' => $c->assignee?->name, 'stopped' => (bool) $c->opted_out_at,
        ]);
    }

    /** Everything a screen needs to show one chat. Used by the inbox and by the lead page. */
    public static function conversation(WaChat $chat): array
    {
        $chat->loadMissing('lead');
        $lead = $chat->lead;
        $user = auth()->user();

        return [
            ...$chat->only('id', 'phone', 'mode', 'unread', 'last_in_at', 'opted_out_at', 'marketing_stopped_at', 'assignee_id'),
            'name' => $lead?->name ?? $chat->name ?? ($chat->phone ? '+'.$chat->phone : 'Hidden number'),
            'first_name' => WaTemplate::firstName($lead?->name ?? $chat->name),
            'lead' => $lead ? [...$lead->only('id', 'number', 'name', 'stage_id', 'owner_id'), 'open' => $user->seesAll() || $lead->owner_id === $user->id] : null,
            'blocked' => $blocked = WhatsApp::blocked($chat, $lead),
            'ai_ready' => $chat->mode === 'person' && $lead && ! $blocked && self::aiReady(), 'suggested' => $chat->mode === 'ai' ? self::suggested($chat) : null,
            ...self::messages($chat),
        ];
    }

    private static function aiReady(): bool
    {
        return AiAgent::current()->active && ! Ai::problem();
    }

    /** The AI's answer that waits for a person to approve it. */
    private static function suggested(WaChat $chat): ?array
    {
        $turn = AiTurn::where(['chat_id' => $chat->id, 'status' => 'waiting'])->with(['chat', 'lead:id,name', 'message:id,type,body'])->latest('id')->first();

        return $turn ? SuggestedReplyController::row($turn) : null;
    }

    private static function messages(WaChat $chat, ?int $before = null): array
    {
        $rows = $chat->messages()->with('user:id,name')->when($before, fn ($q) => $q->where('id', '<', $before))->latest('id')->limit(self::PAGE + 1)->get();

        return ['messages' => $rows->take(self::PAGE)->reverse()->values()->map(fn (WaMessage $m) => $m->toScreen())->all(), 'more' => $rows->count() > self::PAGE];
    }

    public function older(Request $request, WaChat $chat): JsonResponse
    {
        return response()->json(self::messages($this->mine($chat), $request->validate(['before' => 'required|integer'])['before']));
    }

    /** Asked every few seconds by open screens, so it does as little as possible. */
    public function pulse(): JsonResponse
    {
        return response()->json(['pulse' => WhatsApp::pulse()]);
    }

    public function read(WaChat $chat): \Illuminate\Http\Response
    {
        if ($this->mine($chat)->unread) {
            $chat->update(['unread' => 0]);
            MarkWhatsAppRead::dispatch($chat->id);
        }

        return response()->noContent();
    }

    public function send(Request $request, WaChat $chat): RedirectResponse
    {
        $this->mine($chat);
        $data = $request->validate(['body' => 'nullable|required_without:file|string|max:4096', 'file' => 'nullable|file|max:'.(WhatsApp::MAX_BYTES / 1024).'|mimetypes:'.implode(',', array_keys(WhatsApp::FILES)).',audio/x-m4a'],
            ['body.required_without' => 'Write a message first.', 'file.mimetypes' => 'WhatsApp does not accept this kind of file.', 'file.max' => 'Choose a file of at most 15 MB.']);
        if ($file = $request->file('file')) {
            $caption = (string) ($data['body'] ?? '');
            if (mb_strlen($caption) > 1024) {
                throw ValidationException::withMessages(['body' => 'The text with a file can have at most 1,024 letters.']);
            }
            $mime = $file->getMimeType() === 'audio/x-m4a' ? 'audio/mp4' : $file->getMimeType();
            $image = str_starts_with($mime, 'image/');
            $mime = $image ? 'image/jpeg' : $mime;
            $path = 'companies/'.app(Tenant::class)->id().'/whatsapp/'.now()->format('Y-m').'/'.Str::random(40).'.'.WhatsApp::FILES[$mime];
            // Photos are made smaller and lose their hidden position data before they leave.
            Storage::disk('local')->put($path, $image ? AttachmentController::cleanImage($file) : $file->getContent());
            try {
                WhatsApp::media($chat, $path, $mime, basename($file->getClientOriginalName()), $caption);
            } catch (ValidationException $e) {
                Storage::disk('local')->delete($path);
                throw $e;
            }
        } else {
            WhatsApp::text($chat, $data['body']);
        }
        self::takeOver($chat);
        AuditLog::record('sent a WhatsApp message', $chat->loadMissing('lead')->lead ?? $chat);

        return back();
    }

    /** When a person writes, the bot or AI stops answering in this chat. */
    public static function takeOver(WaChat $chat): void
    {
        if ($chat->mode !== 'person') {
            $chat->update(['mode' => 'person']);
        }
    }

    private function templateData(Request $request): array
    {
        $data = $request->validate(['template_id' => ['required', $this->own('wa_templates')], 'values' => 'array|max:30', 'values.*' => 'nullable|string|max:1500']);

        return [WaTemplate::findOrFail($data['template_id']), array_filter($data['values'] ?? [], fn ($v) => $v !== null)];
    }

    public function template(Request $request, WaChat $chat): RedirectResponse
    {
        $this->mine($chat);
        WhatsApp::sendTemplate($chat, ...$this->templateData($request));
        self::takeOver($chat);
        AuditLog::record('sent a WhatsApp message', $chat->loadMissing('lead')->lead ?? $chat);

        return back();
    }

    /** The first message to a lead is always a template. */
    public function start(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        WhatsApp::sendTemplate($lead, ...$this->templateData($request));
        AuditLog::record('sent a WhatsApp message', $lead);

        return back();
    }

    /** Templates that can be sent now, already filled in for this lead. Offers come last: the first one is chosen when the form opens. */
    public function templates(Request $request): JsonResponse
    {
        $data = $request->validate(['lead' => 'nullable|integer', 'chat' => 'nullable|integer']);
        $lead = isset($data['chat']) ? $this->mine(WaChat::findOrFail($data['chat']))->lead : (isset($data['lead']) ? $this->allow(Lead::findOrFail($data['lead'])) : null);

        return response()->json(WaTemplate::where('status', 'APPROVED')->orderByRaw("category = 'MARKETING'")->orderBy('alias')->orderBy('name')->get()->filter(fn (WaTemplate $t) => $t->problem() === null)->values()
            ->map(fn (WaTemplate $t) => [...$t->toScreen(), 'values' => (object) $t->values($lead)['values']]));
    }

    public function again(WaMessage $message): RedirectResponse
    {
        $this->mine($message->loadMissing('chat')->chat);
        WhatsApp::again($message);

        return back();
    }

    public function assign(Request $request, WaChat $chat): RedirectResponse
    {
        $id = $request->validate(['user_id' => ['nullable', $this->own('users')->where('active', true)]])['user_id'] ?? null;
        $chat->update(['assignee_id' => $id]);
        AuditLog::record($id ? 'gave a WhatsApp chat to someone' : 'removed the person from a WhatsApp chat', $chat);

        return back();
    }

    public function mode(Request $request, WaChat $chat): RedirectResponse
    {
        $this->mine($chat);
        $mode = $request->validate(['mode' => ['required', Rule::in(['person', 'ai'])]])['mode'];
        if ($mode === 'person') {
            // Also ends the bot's questions and drops an answer that waits for approval.
            Handover::release($chat, 'person');
        } elseif (self::aiReady()) {
            $chat->update(['mode' => 'ai']);
        } else {
            return back()->with('error', Ai::problem() ?? 'The AI agent is switched off. A manager can switch it on under AI.');
        }

        return back();
    }

    /** Link the chat to a lead, or make a new lead from it. */
    public function link(Request $request, WaChat $chat): RedirectResponse
    {
        $this->mine($chat);
        $data = $request->validate(['lead_id' => ['nullable', $this->own('leads')->whereNull('deleted_at')], 'name' => 'required_without:lead_id|nullable|string|max:120', 'phone' => ['required_without:lead_id', 'nullable', 'max:20', 'regex:/^[0-9+\-\s()]{10,20}$/']],
            ['phone.regex' => 'Enter a phone number with at least 10 digits.']);
        if (! empty($data['lead_id'])) {
            $lead = $this->allow(Lead::findOrFail($data['lead_id']));
        } else {
            if ($old = Lead::where('phone_key', Lead::phoneKey($data['phone']))->first()) {
                throw ValidationException::withMessages(['phone' => "Lead {$old->number} already has this number. Choose that lead instead."]);
            }
            $source = Source::firstOrCreate(['name' => 'WhatsApp'])->id;
            $lead = Leads::create(['name' => $data['name'], 'phone' => $data['phone'], 'source_id' => $source, 'owner_id' => $request->user()->seesAll() ? null : $request->user()->id]);
        }
        $chat->update(['lead_id' => $lead->id]);
        $lead->log('system', 'WhatsApp chat linked');

        return back()->with('success', "The chat now belongs to lead {$lead->number}.");
    }

    public function askNumber(WaChat $chat): RedirectResponse
    {
        abort_if($this->mine($chat)->phone, 409, 'You already have this number.');
        WhatsApp::askNumber($chat);

        return back();
    }

    /** Takes a plain id: a page of photos should not fill the activity log. */
    public function file(int $id): BinaryFileResponse
    {
        $message = WaMessage::with('chat')->findOrFail($id);
        $this->mine($message->chat);
        abort_unless($message->media_path && Storage::disk('local')->exists($message->media_path), 404);
        $show = in_array(strtok($message->media_mime, '/'), ['image', 'audio', 'video'], true);

        // This kind of response lets phones play sound and video in parts.
        return response()->file(Storage::disk('local')->path($message->media_path), ['Content-Type' => $message->media_mime])
            ->setContentDisposition($show ? 'inline' : 'attachment', $name = str_replace(['/', '\\', '%'], '-', $message->media_name ?? 'file'), Str::ascii($name) ?: 'file');
    }

    public function saveReply(Request $request): RedirectResponse
    {
        $id = $request->integer('id') ?: null;
        $data = $request->validate(['title' => ['required', 'string', 'max:60', Rule::unique('wa_replies')->where('company_id', app(Tenant::class)->id())->ignore($id)], 'body' => 'required|string|max:4096'], [], ['title' => 'name', 'body' => 'text']);
        $id ? WaReply::findOrFail($id)->update($data) : WaReply::create($data);

        return back()->with('success', 'Ready answer saved.');
    }

    public function deleteReply(WaReply $reply): RedirectResponse
    {
        $reply->delete();

        return back();
    }
}
