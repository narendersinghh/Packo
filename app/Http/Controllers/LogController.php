<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Services\Errors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LogController extends Controller
{
    private const SIGN_IN = ['signed in', 'signed out', 'sign-in failed', 'signed out other devices', 'password link made', 'two-step login reset', 'password changed', 'password reset'];

    private const OPENED = ['opened', 'opened PDF'];

    public function activity(Request $request): Response
    {
        $f = $request->validate(['user' => 'nullable|integer', 'q' => 'nullable|string|max:60', 'type' => 'nullable|in:changes,opened,sign_in', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $page = AuditLog::with('user:id,name')->when($f['user'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => match ($v) {
                'opened' => $q->whereIn('action', self::OPENED), 'sign_in' => $q->whereIn('action', self::SIGN_IN), 'changes' => $q->whereNotIn('action', [...self::OPENED, ...self::SIGN_IN]),
            })
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $this->day($v)))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', $this->day($v)->addDay()))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('action', 'like', $this->like($v))->orWhere('summary', 'like', $this->like($v))->orWhere('subject_type', 'like', $this->like($v))))
            ->latest('id')->paginate(50);

        return Inertia::render('Logs', ['tab' => 'activity', 'filters' => (object) $f, 'openErrors' => $this->openErrors(), 'entries' => $this->page($page, fn ($a) => $a->toArray())]);
    }

    public function errors(Request $request): Response
    {
        $f = $request->validate(['kind' => ['nullable', Rule::in(array_keys(Errors::KINDS))], 'show' => 'nullable|in:solved', 'q' => 'nullable|string|max:60']);
        $solved = ($f['show'] ?? null) === 'solved';
        $query = fn () => ErrorLog::mine()->when($solved, fn ($q) => $q->whereNotNull('solved_at'), fn ($q) => $q->whereNull('solved_at'))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('message', 'like', $this->like($v))->orWhere('location', 'like', $this->like($v))->orWhere('page', 'like', $this->like($v))));

        return Inertia::render('Logs', [
            'tab' => 'errors', 'filters' => (object) $f, 'openErrors' => $this->openErrors(), 'kinds' => Errors::KINDS,
            'counts' => (object) $query()->groupBy('kind')->selectRaw('kind, count(*) as n')->pluck('n', 'kind')->all(),
            'entries' => $this->page($query()->with(['user:id,name', 'solver:id,name'])->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))->latest('last_at')->latest('id')->paginate(25), fn ($e) => $e->toArray()),
        ]);
    }

    public function solve(Request $request, int $error): RedirectResponse
    {
        $entry = ErrorLog::mine()->findOrFail($error);
        $solved = $request->validate(['solved' => 'required|boolean'])['solved'];
        $entry->update(['solved_at' => $solved ? now() : null, 'solved_by' => $solved ? auth()->id() : null, 'came_back' => false]);
        AuditLog::record($solved ? 'marked error solved' : 'reopened error', null, null, mb_substr($entry->message, 0, 200));

        return back()->with('success', $solved ? 'Marked as solved. If it happens again, it comes back to this list.' : 'Moved back to open errors.');
    }

    /** Errors from people's browsers. */
    public function report(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => 'required|string|max:100', 'message' => 'required|string|max:2000', 'stack' => 'nullable|string|max:20000', 'parts' => 'nullable|string|max:8000', 'page' => 'required|string|max:300']);
        Errors::fromBrowser($data, $request->userAgent());

        return response()->json(null, 204);
    }

    private function openErrors(): int
    {
        return ErrorLog::mine()->whereNull('solved_at')->count();
    }

    private function day(string $date): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse($date, 'Asia/Kolkata')->timezone(config('app.timezone'));
    }
}
