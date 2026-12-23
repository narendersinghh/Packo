<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CalendarFeed;
use App\Models\Event;
use App\Models\Move;
use App\Models\Survey;
use App\Models\Task;
use App\Models\User;
use App\Services\Ics;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** A private address that Google Calendar or a phone reads every few hours. Anyone who has the address can read it, so it holds little. */
class CalendarFeedController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('CalendarFeed', ['feed' => CalendarFeed::where('user_id', auth()->id())->first(['id', 'team', 'created_at', 'last_read_at'])]);
    }

    /** Makes the address, or a new one that stops the old. */
    public function reset(Request $request): RedirectResponse
    {
        $team = $request->validate(['team' => 'boolean'])['team'] ?? false;
        $token = Str::random(48);
        CalendarFeed::updateOrCreate(['user_id' => auth()->id()], ['token_hash' => hash('sha256', $token), 'team' => $team && $request->user()->seesAll(), 'last_read_at' => null]);
        AuditLog::record('calendar address made');

        return back()->with('success', 'Your calendar address. It is shown only once; you can make a new one any time.')->with('link', route('calendar.feed', $token));
    }

    public function destroy(): RedirectResponse
    {
        CalendarFeed::where('user_id', auth()->id())->delete();
        AuditLog::record('calendar address switched off');

        return back()->with('success', 'Your calendar address no longer works.');
    }

    public function feed(string $token): HttpResponse
    {
        $feed = CalendarFeed::withoutGlobalScopes()->where('token_hash', hash('sha256', $token))->firstOrFail();
        $user = User::with('company')->findOrFail($feed->user_id);
        abort_unless($user->active, 404);
        app(Tenant::class)->set($user->company);
        if (! $feed->last_read_at?->gt(now()->subMinutes(10))) {
            $feed->update(['last_read_at' => now()]);
        }
        $team = $feed->team && $user->seesAll();
        $range = [today()->subDays(30), today()->addDays(365)];
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'packo';
        $ics = new Ics('Packo'.($team ? ', team' : ''));
        $add = fn (string $kind, $m, string $title, $start, $end = null, ?string $place = null, bool $allDay = false, string $url = '/') => $ics->add("{$kind}-{$m->id}@{$host}", self::plain($title), $start, $end, $m->updated_at, url($url), $place ? self::plain($place) : null, $allDay);

        Task::where(['assignee_id' => $user->id, 'status' => 'pending'])->whereBetween('due_at', $range)->with('lead:id,name')->orderBy('due_at')->limit(1000)->get()
            ->each(fn ($t) => $add('task', $t, $t->title.($t->lead ? ": {$t->lead->name}" : ''), $t->due_at, url: $t->lead_id ? "/leads/{$t->lead_id}?tab=tasks" : '/tasks'));
        Event::where('user_id', $user->id)->whereBetween('starts_at', $range)->orderBy('starts_at')->limit(500)->get()
            ->each(fn ($e) => $add('event', $e, $e->title, $e->starts_at, $e->ends_at, url: $e->lead_id ? "/leads/{$e->lead_id}" : '/calendar'));
        // A surveyor who no longer works with the lead still has the visit; everyone else sees only their own leads.
        Survey::where('status', 'scheduled')->whereBetween('scheduled_at', $range)->whereHas('lead')->when(! $team, fn ($q) => $q->where(fn ($q) => $q->where('surveyor_id', $user->id)->orWhereHas('lead', fn ($q) => $q->where('owner_id', $user->id))))
            ->with('lead')->orderBy('scheduled_at')->limit(500)->get()
            ->each(fn ($s) => $add('survey', $s, "Survey: {$s->lead->name}", $s->scheduled_at, $s->scheduled_at->copy()->addHour(), $s->mode === 'visit' ? $s->lead->address('pickup') : null, url: "/surveys/{$s->id}"));
        $days = ['packing_date' => ['pack', 'Packing', 'pickup'], 'loading_date' => ['load', 'Loading', 'pickup'], 'delivery_date' => ['deliver', 'Delivery', 'drop']];
        Move::whereNotIn('status', ['cancelled', 'closed'])->whereHas('lead', fn ($q) => $q->when(! $team, fn ($q) => $q->where('owner_id', $user->id)))
            ->where(fn ($q) => collect($days)->each(fn ($d, $column) => $q->orWhereBetween($column, $range)))->with('lead')->limit(500)->get()
            ->each(function ($m) use ($days, $add) {
                foreach ($days as $column => [$kind, $word, $end]) {
                    if ($m->$column) {
                        $add($kind, $m, "{$word}: {$m->lead->name} ({$m->number})", $m->$column, null, $m->lead->address($end), true, "/jobs/{$m->id}");
                    }
                }
            });

        return response((string) $ics, 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'inline; filename="packo.ics"', 'Cache-Control' => 'private, max-age=900', 'X-Robots-Tag' => 'noindex']);
    }

    /** People type phone numbers and prices into titles. They do not belong in a calendar that anyone with the address can read. */
    private static function plain(string $text): string
    {
        $text = preg_replace(['/(?:₹|\brs\.?|\binr)\s*[\d,.]*\d(?:\s*(?:k|lakhs?|crores?)\b)?(?:\s*\/-)?/iu', '/\b\d[\d,.]*\s*(?:\/-|rupees\b|lakhs?\b)/iu'], '…', $text);
        $text = preg_replace_callback('/\+?\d[\d\s().\-]*\d/', fn ($m) => strlen(preg_replace('/\D/', '', $m[0])) >= 10 || preg_match('/\d{7,}/', $m[0]) ? '…' : $m[0], $text);

        return trim($text);
    }
}
