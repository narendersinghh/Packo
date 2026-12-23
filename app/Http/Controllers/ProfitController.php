<?php

namespace App\Http\Controllers;

use App\Models\Move;
use App\Services\Profit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/** Profit by month, counted in the month the goods are loaded. For managers only. */
class ProfitController extends Controller
{
    private const PARTS = ['income', 'expenses', 'vendor', 'labour', 'material', 'claims', 'cost', 'profit'];

    public function __invoke(Request $request): Response
    {
        $f = $request->validate(['month' => 'nullable|date_format:Y-m|after:2000-01|before:2100-01']);
        $month = Carbon::createFromFormat('!Y-m', $f['month'] ?? today()->format('Y-m'));
        // The twelve months that end with this month, or with the chosen one when it is later.
        $last = $month->copy()->max(today()->startOfMonth());
        $first = $month->copy()->min($last->copy()->subMonths(11));
        if ($first->diffInMonths($last) > 11.5) {
            $last = $first->copy()->addMonths(11);
        }
        $all = Move::whereBetween('loading_date', [$first->toDateString(), $last->copy()->endOfMonth()->toDateString()]);
        $profits = Profit::of($all);
        $months = [];
        for ($m = $last->copy(); $m >= $first; $m->subMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'jobs' => 0, 'waiting' => 0] + array_fill_keys(self::PARTS, 0);
        }
        foreach ((clone $all)->toBase()->get(['id', 'loading_date']) as $move) {
            $key = substr($move->loading_date, 0, 7);
            $p = $profits[$move->id];
            if ($p['basis'] === 'none' && ! $p['cost'] && ! $p['waiting']) {
                continue;
            }
            $months[$key]['jobs']++;
            foreach ([...self::PARTS, 'waiting'] as $part) {
                $months[$key][$part] += $p[$part];
            }
        }
        $jobs = Move::whereBetween('loading_date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])->with('lead:id,name')->orderBy('loading_date')->orderBy('id')->paginate(50, ['id', 'lead_id', 'number', 'status', 'loading_date']);

        return Inertia::render('Operations/Profit', ['month' => $month->format('Y-m'), 'months' => array_values(array_map(fn ($m) => [...$m, 'margin' => Profit::margin($m['income'], $m['profit'])], $months)),
            'jobs' => $this->page($jobs, fn ($m) => [...$m->only('id', 'number', 'status'), 'loading_date' => $m->loading_date->toDateString(), 'customer' => $m->lead?->name, ...$profits[$m->id]]),
            'undated' => Move::whereNull('loading_date')->where('status', '!=', 'cancelled')->count()]);
    }
}
