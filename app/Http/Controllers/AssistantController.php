<?php

namespace App\Http\Controllers;

use App\Models\AssistantAction;
use App\Models\AssistantMessage;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Services\Ai;
use App\Services\Assistant;
use App\Services\AssistantTools;
use App\Support\AiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AssistantController extends Controller
{
    public function show(): Response
    {
        $messages = AssistantMessage::where('user_id', auth()->id())->with('actions.lead:id,name')->latest('id')->limit(60)->get()->reverse()->values();

        return Inertia::render('Assistant', ['messages' => $messages->map($this->row(...)), 'problem' => Ai::problem()]);
    }

    private function row(AssistantMessage $m): array
    {
        return [...$m->only('id', 'role', 'body', 'created_at'), 'actions' => $m->actions->map(fn ($a) => $a->only('id', 'type', 'data', 'status', 'lead_id') + ['label' => AssistantTools::ACTIONS[$a->type], 'lead' => $a->lead?->name])];
    }

    public function ask(Request $request): JsonResponse
    {
        $question = trim($request->validate(['question' => 'required|string|max:4000'])['question']);
        // Several look-ups can take longer than a normal page.
        set_time_limit(110);
        try {
            $answer = Assistant::reply($request->user(), $question);
        } catch (AiProblem $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->row($answer));
    }

    public function clear(): RedirectResponse
    {
        AssistantMessage::where('user_id', auth()->id())->delete();

        return back();
    }

    public function carryOut(Request $request, AssistantAction $action): JsonResponse
    {
        abort_unless($action->user_id === auth()->id(), 403);
        $edits = $request->validate(['text' => 'sometimes|required|string|max:10000', 'subject' => 'sometimes|required|string|max:200']);
        // Pressing twice carries it out once.
        if (! AssistantAction::whereKey($action->id)->where('status', 'waiting')->update(['status' => 'done'])) {
            return response()->json(['message' => 'This was already done or dismissed.'], 422);
        }
        try {
            // Only words that were already part of the proposal can be edited here.
            $data = [...$action->data, ...array_intersect_key($edits, $action->data)];
            $message = (new AssistantTools($request->user()))->carryOut($action->type, $action->lead_id, $data);
        } catch (ValidationException $e) {
            AssistantAction::whereKey($action->id)->update(['status' => 'waiting']);

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            // A message may have gone out before the error, so only the other changes can be tried again.
            if (! in_array($action->type, ['whatsapp', 'email'], true)) {
                AssistantAction::whereKey($action->id)->update(['status' => 'waiting']);
            }
            throw $e;
        }
        AssistantAction::whereKey($action->id)->update(['data' => json_encode($data)]);
        AuditLog::record('used the assistant: '.$action->type, Lead::find($action->lead_id));

        return response()->json(['message' => $message]);
    }

    public function dismiss(AssistantAction $action): JsonResponse
    {
        abort_unless($action->user_id === auth()->id(), 403);
        AssistantAction::whereKey($action->id)->where('status', 'waiting')->update(['status' => 'dismissed']);

        return response()->json([]);
    }

    public function summary(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        set_time_limit(90);
        try {
            Assistant::summarise($request->user(), $lead);
        } catch (AiProblem $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }
}
