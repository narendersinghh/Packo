<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CallReport;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CallReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $f = $request->validate(['period' => 'nullable|in:today,7d,30d,month,last_month,year', 'person' => 'nullable|integer']);
        $me = $request->user();
        $range = DashboardController::period($f['period'] ?? null);
        // Sales staff see their own figures. The leaderboard is the only place where they see others.
        $person = $me->seesAll() ? (int) ($f['person'] ?? 0) ?: null : $me->id;
        $hidden = (bool) app(Tenant::class)->company()->setting('hide_leaderboard');
        $report = new CallReport($range, $person);
        $everyone = ! $hidden || $me->seesAll() ? (new CallReport($range))->people() : null;

        return Inertia::render('Calls/Report', [
            'period' => $f['period'] ?? '30d', 'person' => $person, 'people' => $person === null && $everyone ? $everyone : $report->people(),
            'hours' => $report->hours(), 'trend' => $report->trend(), 'outcomes' => (object) $report->outcomes()->all(), 'creditDays' => CallReport::CREDIT_DAYS, 'boardHidden' => $hidden,
            'board' => $everyone ? $this->board($everyone, $me) : null,
        ]);
    }

    /** Active people only, ranked by bookings, then by leads reached. Money is shown to managers only. */
    private function board($people, User $me): array
    {
        $active = User::inCompany()->where('active', true)->pluck('id')->flip();
        $rank = 0;
        $last = null;

        return $people->filter(fn ($p) => $active->has($p['user_id']))->sortBy([['bookings', 'desc'], ['reached', 'desc'], ['talk', 'desc']])->values()->map(function ($p, $i) use (&$rank, &$last, $me) {
            $score = [$p['bookings'], $p['reached'], $p['talk']];
            $rank = $score === $last ? $rank : $i + 1;
            $last = $score;

            return ['rank' => $rank, ...array_intersect_key($p, array_flip(['user_id', 'made', 'reached', 'talk', 'bookings', 'conversion', ...($me->seesAll() ? ['value'] : [])]))];
        })->all();
    }

    public function visibility(Request $request): RedirectResponse
    {
        $hidden = $request->validate(['hidden' => 'required|boolean'])['hidden'];
        $company = app(Tenant::class)->company();
        $company->update(['settings' => [...($company->settings ?? []), 'hide_leaderboard' => (bool) $hidden]]);

        return back()->with('success', $hidden ? 'Sales staff no longer see the leaderboard.' : 'Everyone can see the leaderboard.');
    }
}
