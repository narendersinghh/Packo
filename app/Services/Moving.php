<?php

namespace App\Services;

use App\Jobs\CheckPayLinks;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Move;
use App\Models\MoveLink;
use App\Models\Task;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Shared rules for everything that happens during a move. */
class Moving
{
    /** Percentages stay at zero until the admin enters the company's own. */
    public const DEFAULTS = ['fov_percent' => 0, 'insurance_percent' => 0, 'risk_terms' => '', 'review_url' => '', 'claim_days' => 15, 'manager_id' => null];

    public static function settings(): array
    {
        return [...self::DEFAULTS, ...array_intersect_key(app(Tenant::class)->company()->settings['moving'] ?? [], self::DEFAULTS)];
    }

    /** The only place that changes the status of a job, for staff and for the crew. $by names a person who has no Packo account. */
    public static function setStatus(Move $move, string $status, ?string $by = null): void
    {
        DB::transaction(function () use ($move, $status, $by) {
            $row = Move::lockForUpdate()->findOrFail($move->id);
            if ($by && $row->status === $status) {
                return;
            }
            $done = in_array($status, ['delivered', 'closed'], true);
            $row->update(['status' => $status, 'delivered_at' => $done ? ($row->delivered_at ?? now()) : null]);
            $row->lead->log('job', "Job {$row->number}: ".str_replace('_', ' ', $status).($by ? " ({$by})" : ''));
            if ($done) {
                Leads::reach($row->lead, 'won');
            }
            if ($status === 'cancelled') {
                CheckPayLinks::dispatch($row->lead_id);
            }
            Automations::fire('job_status', $row->lead, ['key' => "job:{$row->id}:{$status}", 'status' => $status]);
        });
        $move->refresh();
        self::tellDelivered($move);
    }

    /** Once for each job, even when its status goes back and forth. */
    private static function tellDelivered(Move $move): void
    {
        if (! in_array($move->status, ['delivered', 'closed'], true)
            || Move::whereKey($move->id)->whereNull('delivered_told_at')->toBase()->update(['delivered_told_at' => now()]) === 0) {
            return;
        }
        Automations::fire('delivered', $move->lead, ['move_id' => $move->id, 'job' => $move->number, 'link' => self::feedbackLink($move)]);
    }

    /** A fresh customer link for messages about feedback. None when staff switched the customer's link off. */
    private static function feedbackLink(Move $move): ?string
    {
        $last = MoveLink::where(['move_id' => $move->id, 'kind' => 'track'])->latest('id')->first();
        if ($last && ! $last->active) {
            return null;
        }

        return MoveLink::make($move, 'track', ['shares' => $last->shares ?? array_keys(MoveLink::SHARES), 'expires_at' => $last->expires_at ?? now()->addDays(60)->endOfDay()])[1];
    }

    /** The person who handles unhappy customers and claims: the one chosen by the admin, or else the first active manager. */
    public static function manager(): ?User
    {
        $people = User::inCompany()->where('active', true)->whereIn('role', ['manager', 'admin'])->orderByRaw("role = 'admin'")->orderBy('id')->get();

        return $people->firstWhere('id', self::settings()['manager_id']) ?? $people->first();
    }

    public static function askManager(Lead $lead, string $title, ?string $notes = null): void
    {
        if ($manager = self::manager()) {
            Task::create(['lead_id' => $lead->id, 'assignee_id' => $manager->id, 'title' => mb_substr($title, 0, 160), 'type' => 'Other', 'priority' => 'high', 'notes' => $notes, 'due_at' => now()->addHours(2)]);
        }
    }

    /** What the customer still has to pay for this job: open invoices, plus the quotation when it is not invoiced yet. */
    public static function due(Move $move): array
    {
        $invoices = Invoice::where(['type' => 'invoice', 'status' => 'issued'])
            ->where(fn ($q) => $q->where('move_id', $move->id)->when($move->quotation_id, fn ($q, $id) => $q->orWhere('quotation_id', $id)))->get(['id', 'quotation_id', 'balance_paise']);
        $due = (int) $invoices->sum(fn ($i) => max(0, $i->balance_paise));
        $quoted = $move->quotation && ! $invoices->contains('quotation_id', $move->quotation_id) ? $move->quotation->total_paise : 0;

        return ['due' => $due + ($quoted ? max(0, $quoted - max(0, Billing::unallocated($move->lead_id))) : 0), 'invoiced' => $invoices->isNotEmpty(), 'known' => $quoted > 0 || $invoices->isNotEmpty()];
    }
}
