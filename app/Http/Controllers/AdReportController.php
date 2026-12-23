<?php

namespace App\Http\Controllers;

use App\Models\CapturedLead;
use App\Models\Lead;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Which source, campaign and ad brought leads and bookings. A lead counts for the first enquiry that made it. */
class AdReportController extends Controller
{
    private const GROUPS = ['source' => 'l.source_id', 'campaign' => 'coalesce(c.campaign_id, c.campaign)', 'ad' => 'coalesce(c.ad_id, c.ad)', 'form' => 'coalesce(c.form_id, c.form)', 'page' => 'c.landing_page'];

    public function show(Request $request): Response
    {
        $f = $request->validate(['by' => ['nullable', Rule::in(array_keys(self::GROUPS))], 'period' => 'nullable|string|max:12', 'source' => ['nullable', 'integer']]);
        $by = $f['by'] ?? 'source';
        $range = DashboardController::period($f['period'] ?? null);
        $leads = fn () => DB::table('leads as l')->where('l.company_id', $request->user()->company_id)->whereNull('l.deleted_at')
            ->when(! $request->user()->seesAll(), fn ($q) => $q->where('l.owner_id', $request->user()->id))
            ->whereBetween('l.created_at', $range)->when($f['source'] ?? null, fn ($q, $v) => $q->where('l.source_id', $v))
            ->leftJoin('captured_leads as c', 'c.origin_lead_id', '=', 'l.id');
        $sums = 'count(*) as total, coalesce(sum(l.booked_at is not null), 0) as booked, coalesce(sum(case when l.booked_at is not null then l.value_paise else 0 end), 0) as value, coalesce(sum(l.lost_reason_id is not null), 0) as lost';
        $number = fn ($r) => ['total' => (int) $r->total, 'booked' => (int) $r->booked, 'value' => (int) $r->value, 'lost' => (int) $r->lost];
        $key = self::GROUPS[$by];
        $name = $by === 'source' ? 'null' : ($by === 'page' ? 'max(c.landing_page)' : "max(c.{$by})");
        // The same campaign number can come from two services, so the source is part of the group.
        $rows = $leads()->selectRaw("{$key} as id, l.source_id, {$name} as name, {$sums}")->groupByRaw("{$key}, l.source_id")->orderByDesc('booked')->orderByDesc('total')->limit(200)->get();
        $again = CapturedLead::whereIn('result', ['joined', 'reopened'])->whereBetween('created_at', $range)->when($f['source'] ?? null, fn ($q, $v) => $q->where('source_id', $v))
            ->when(! $request->user()->seesAll(), fn ($q) => $q->whereIn('lead_id', Lead::visibleTo($request->user())->select('id')))->count();

        return Inertia::render('AdReport', ['filters' => (object) $f, 'by' => $by, 'period' => $f['period'] ?? '30d', 'total' => $number($leads()->selectRaw($sums)->first()), 'again' => $again,
            'rows' => $rows->map(fn ($r) => ['id' => $r->id, 'source_id' => $r->source_id, 'name' => $r->name, ...$number($r)])]);
    }

    /** Some services send only numbers. A name given here is used for old and new leads. */
    public function name(Request $request): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['campaign', 'ad', 'form'])], 'id' => 'required|string|max:60', 'source_id' => ['nullable', $this->own('sources')], 'name' => 'required|string|max:190']);
        $changed = CapturedLead::where($data['kind'].'_id', $data['id'])->where('source_id', $data['source_id'] ?? null)->update([$data['kind'] => $data['name']]);

        return back()->with($changed ? 'success' : 'error', $changed ? 'Name saved.' : 'Nothing has this number.');
    }
}
