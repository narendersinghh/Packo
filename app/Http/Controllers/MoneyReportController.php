<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Support\India;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MoneyReportController extends Controller
{
    private const SPLIT = ['taxable_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'round_off_paise', 'total_paise'];

    /** Days past the due date. An invoice due today is 0 days late and still in the first group. */
    private const AGES = ['not_due' => 'days < 0', 'd0_30' => 'days between 0 and 30', 'd31_60' => 'days between 31 and 60', 'd61_90' => 'days between 61 and 90', 'd90_plus' => 'days > 90'];

    private function filters(Request $request): array
    {
        $f = $request->validate(['tab' => ['nullable', Rule::in(['ageing', 'revenue'])], 'branch' => 'nullable|integer', 'year' => 'nullable|integer|between:2000,2100']);

        return ['tab' => $f['tab'] ?? 'ageing', 'branch' => $f['branch'] ?? null, 'year' => (int) ($f['year'] ?? (today()->month >= 4 ? today()->year : today()->year - 1))];
    }

    private function documents(array $f): Builder
    {
        return $this->visible(Invoice::where('status', 'issued'))->when($f['branch'], fn ($q, $v) => $q->where('branch_id', $v));
    }

    public function show(Request $request): Response
    {
        $f = $this->filters($request);

        return Inertia::render('MoneyReports', ['filters' => $f, 'data' => $f['tab'] === 'revenue' ? $this->revenue($f) : $this->ageing($f)]);
    }

    private function owed(array $f): Builder
    {
        return $this->documents($f)->where('type', 'invoice')->where('balance_paise', '>', 0);
    }

    private function ageing(array $f): array
    {
        $rows = $this->owed($f)->toBase()->select('lead_id', 'customer_name', 'balance_paise')->selectRaw('datediff(?, coalesce(due_date, issue_date)) as days', [today()->toDateString()]);
        $sums = implode(', ', array_map(fn ($k, $when) => "cast(sum(case when {$when} then balance_paise else 0 end) as signed) as {$k}", array_keys(self::AGES), self::AGES)).', cast(sum(balance_paise) as signed) as total, count(*) as invoices';
        $page = DB::query()->fromSub($rows, 'r')->selectRaw("lead_id, max(customer_name) as name, max(days) as oldest, {$sums}")->groupBy('lead_id')->orderByDesc('total')->orderBy('lead_id')->paginate(50);

        return ['totals' => DB::query()->fromSub($rows, 'r')->selectRaw($sums)->first(), 'customers' => $this->page($page, fn ($r) => (array) $r)];
    }

    /** Each month of the financial year: what was billed, what was credited, and the difference. A credit note counts in the month it was issued. */
    private function revenue(array $f): array
    {
        $from = sprintf('%d-04-01', $f['year']);
        $rows = $this->documents($f)->whereBetween('issue_date', [$from, sprintf('%d-03-31', $f['year'] + 1)])->toBase()
            ->selectRaw("date_format(issue_date, '%Y-%m') as month, type, count(*) as documents, ".implode(', ', array_map(fn ($c) => "cast(sum({$c}) as signed) as {$c}", self::SPLIT)))->groupBy('month', 'type')->get()->groupBy('month');
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $month = date('Y-m', strtotime("{$from} +{$i} months"));
            $of = fn (string $type) => collect($rows[$month] ?? [])->firstWhere('type', $type);
            [$billed, $credited] = [$of('invoice'), $of('credit_note')];
            $months[] = ['month' => $month, 'invoices' => (int) $billed?->documents, 'credit_notes' => (int) $credited?->documents, 'billed' => (int) $billed?->total_paise, 'credited' => (int) $credited?->total_paise,
                ...array_combine(self::SPLIT, array_map(fn ($c) => (int) $billed?->$c - (int) $credited?->$c, self::SPLIT))];
        }

        return ['months' => $months];
    }

    public function export(Request $request): StreamedResponse
    {
        $f = $this->filters($request);
        $documents = $request->boolean('documents');
        $money = fn (int $paise) => number_format($paise / 100, 2, '.', '');
        $branches = Branch::pluck('name', 'id');
        AuditLog::record('exported report', null, null, $f['tab'].($documents ? ' documents' : ''));
        [$head, $rows] = match (true) {
            $f['tab'] === 'ageing' => [['Invoice', 'Date', 'Due date', 'Customer', 'Phone', 'Branch', 'Total', 'Balance', 'Days late', 'Group'],
                $this->owed($f)->lazyById(500)->map(function ($i) use ($money, $branches) {
                    $days = (int) ($i->due_date ?? $i->issue_date)->diffInDays(today());
                    $group = match (true) {
                        $days < 0 => 'Not due', $days <= 30 => '0 to 30', $days <= 60 => '31 to 60', $days <= 90 => '61 to 90', default => 'Over 90'
                    };

                    return [$i->number, $i->issue_date->format('Y-m-d'), $i->due_date?->format('Y-m-d'), $i->customer_name, $i->customer_phone, $branches[$i->branch_id] ?? '', $money($i->total_paise), $money($i->balance_paise), max(0, $days), $group];
                })],
            $documents => [['Number', 'Type', 'Date', 'Customer', 'Customer GSTIN', 'Place of supply', 'Our GSTIN', 'Branch', 'Against invoice', 'Taxable value', 'CGST', 'SGST', 'IGST', 'Round off', 'Total'],
                $this->documents($f)->whereBetween('issue_date', [sprintf('%d-04-01', $f['year']), sprintf('%d-03-31', $f['year'] + 1)])->with('original:id,number')->lazyById(500)->map(function ($i) use ($money, $branches) {
                    // Credit notes are negative, so a column can simply be added up.
                    $sign = $i->type === 'credit_note' ? -1 : 1;

                    return [$i->number, $sign < 0 ? 'Credit note' : 'Invoice', $i->issue_date->format('Y-m-d'), $i->customer_name, $i->customer_gstin, India::STATES[$i->place_of_supply] ?? $i->place_of_supply, $i->issuer()['gstin'], $branches[$i->branch_id] ?? '', $i->original?->number,
                        ...array_map(fn ($c) => $money($sign * $i->$c), self::SPLIT)];
                })],
            default => [['Month', 'Invoices', 'Credit notes', 'Billed', 'Credited', 'Taxable value', 'CGST', 'SGST', 'IGST', 'Round off', 'Net total'],
                array_map(fn ($m) => [$m['month'], $m['invoices'], $m['credit_notes'], $money($m['billed']), $money($m['credited']), ...array_map(fn ($c) => $money($m[$c]), self::SPLIT)], $this->revenue($f)['months'])],
        };

        return response()->streamDownload(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $head, escape: '');
            foreach ($rows as $row) {
                // Plain numbers may be negative; everything else that looks like a formula is made harmless.
                fputcsv($out, array_map(fn ($v) => preg_match('/^-?\d+(\.\d+)?$/', (string) $v) ? $v : $this->cell($v), $row), escape: '');
            }
        }, $f['tab'].'-'.date('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }
}
