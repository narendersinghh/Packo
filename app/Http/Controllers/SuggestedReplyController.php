<?php

namespace App\Http\Controllers;

use App\Models\AiTurn;
use App\Models\WaChat;
use App\Services\WhatsAppAgent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Answers the AI agent suggests. Each one is sent only after a person presses Send. */
class SuggestedReplyController extends Controller
{
    /** Suggestions in chats this person may see. */
    public static function waiting(): Builder
    {
        return AiTurn::where('status', 'waiting')->whereIn('chat_id', WaChat::visibleTo(auth()->user())->where('mode', 'ai')->select('id'));
    }

    public static function row(AiTurn $t): array
    {
        return [...$t->only('id', 'reply', 'saved', 'lead_id', 'created_at'), 'who' => $t->lead->name ?? $t->chat->name ?? $t->chat->phone ?? 'Hidden number', 'message' => $t->message?->body ?? '('.($t->message->type ?? 'message').')', 'open' => $t->chat->open()];
    }

    public function index(): Response
    {
        return Inertia::render('Ai/Replies', ['turns' => $this->page(self::waiting()->with(['chat', 'lead:id,name', 'message:id,type,body'])->oldest('id')->paginate(20), self::row(...))]);
    }

    private function may(AiTurn $turn): void
    {
        abort_unless(WaChat::visibleTo(auth()->user())->whereKey($turn->chat_id)->exists(), 403);
    }

    public function send(Request $request, AiTurn $turn): RedirectResponse
    {
        $this->may($turn);
        WhatsAppAgent::approve($turn, trim($request->validate(['body' => 'required|string|max:3000'])['body']), $request->user());

        return back()->with('success', 'Sent on WhatsApp.');
    }

    public function dismiss(AiTurn $turn): RedirectResponse
    {
        $this->may($turn);
        AiTurn::whereKey($turn->id)->where('status', 'waiting')->update(['status' => 'dismissed', 'decided_by' => auth()->id(), 'decided_at' => now()]);

        return back();
    }
}
