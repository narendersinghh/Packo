<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Models\Lead;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/** Writes to the activity log who opened which record or PDF. */
class RecordOpened
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /** Runs after the page is sent, so nobody waits for it. */
    public function terminate(Request $request, Response $response): void
    {
        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200 || $request->hasHeader('X-Inertia-Partial-Data') || $request->header('Purpose') === 'prefetch') {
            return;
        }
        $record = collect($request->route()?->parameters() ?? [])->first(fn ($p) => $p instanceof Model);
        if (! $record) {
            return;
        }
        $action = str_ends_with($request->path(), '/pdf') ? 'opened PDF' : 'opened';
        // Going back and forth between pages is one visit.
        if (Cache::add('opened:'.implode(':', [$request->user()->id, $action, class_basename($record), $record->getKey()]), 1, now()->addMinutes(30))) {
            AuditLog::record($action, $record);
        }
    }
}
