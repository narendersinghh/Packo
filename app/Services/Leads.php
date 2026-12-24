<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadStageChange;
use App\Models\Stage;
use App\Models\Task;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Leads
{
    public static function create(array $data): Lead
    {
        return DB::transaction(function () use ($data) {
            $stage = isset($data['stage_id']) ? Stage::findOrFail($data['stage_id']) : self::stage('initial');
            $auto = empty($data['owner_id']) && app(Tenant::class)->company()->setting('auto_assign');
            $lead = Lead::create([
                ...$data,
                'number' => Numbers::nextLead(),
                'phone_key' => Lead::phoneKey($data['phone']),
                'stage_id' => self::stage('initial')->id,
                'lost_reason_id' => null,
                'owner_id' => $data['owner_id'] ?? ($auto ? self::nextOwner()?->id : null),
                'created_by' => auth()->id(),
            ]);
            LeadStageChange::create(['lead_id' => $lead->id, 'to_stage_id' => $lead->stage_id, 'user_id' => auth()->id()]);
            $lead->log('system', 'Lead created from '.($lead->source?->name ?? 'manual entry'));
            if ($lead->owner_id) {
                $lead->log('owner', 'Assigned to '.$lead->owner->name.($auto ? ' (in turn)' : ''));
            }
            if ($stage->id !== $lead->stage_id) {
                self::moveTo($lead, $stage, $data['lost_reason_id'] ?? null);
            }
            Automations::fire('lead_created', $lead, ['key' => "lead:{$lead->id}"]);

            return $lead;
        });
    }

    /** The available person who has waited longest since their last lead. */
    public static function nextOwner(): ?User
    {
        $user = User::inCompany()->where(['active' => true, 'available' => true, 'in_rotation' => true])
            ->orderByRaw('last_assigned_at is not null')->orderBy('last_assigned_at')->orderBy('id')->lockForUpdate()->first();
        if ($user) {
            // Kept to the microsecond, so leads arriving in the same second still take turns.
            User::whereKey($user->id)->toBase()->update(['last_assigned_at' => now()->format('Y-m-d H:i:s.u')]);
        }

        return $user;
    }

    public static function stage(string $kind): Stage
    {
        return Stage::when($kind === 'initial', fn ($q) => $q->where('is_initial', true), fn ($q) => $q->where('kind', $kind))
            ->orderBy('position')->firstOrFail();
    }

    public static function moveTo(Lead $lead, Stage $stage, ?int $lostReasonId = null): void
    {
        if ($lead->stage_id === $stage->id) {
            return;
        }
        if ($stage->kind === 'lost' && ! $lostReasonId) {
            throw ValidationException::withMessages(['lost_reason_id' => 'Choose why this lead was lost.']);
        }
        DB::transaction(function () use ($lead, $stage, $lostReasonId) {
            $from = $lead->stage_id;
            $same = $lead->loadMissing('stage')->stage?->kind === $stage->kind;
            $lead->update([
                'stage_id' => $stage->id,
                'lost_reason_id' => $stage->kind === 'lost' ? $lostReasonId : null,
                'booked_at' => match ($stage->kind) {
                    'booked', 'won' => $lead->booked_at ?? now(),
                    default => null,
                },
                // Moving between two finished stages is not a new ending, so reports keep the date.
                'closed_at' => in_array($stage->kind, ['won', 'lost'], true) ? (($same ? $lead->closed_at : null) ?? now()) : null,
            ]);
            $lead->unsetRelation('stage')->load('lostReason');
            $change = LeadStageChange::create(['lead_id' => $lead->id, 'from_stage_id' => $from, 'to_stage_id' => $stage->id, 'user_id' => auth()->id()]);
            $lead->log('stage', 'Moved to '.$stage->name.($stage->kind === 'lost' ? ': '.$lead->lostReason?->name : ''));
            Automations::fire('stage_changed', $lead, ['key' => "stage:{$change->id}", 'stage_id' => $stage->id]);
        });
    }

    /** A lost customer who shows interest again starts at the first stage. While a lead is closed, nobody is reminded of it. */
    public static function reopen(Lead $lead, User $by): void
    {
        if ($lead->loadMissing('stage')->stage->kind !== 'lost') {
            return;
        }
        self::moveTo($lead, self::stage('initial'));
        // Somebody who left keeps their closed leads, but cannot look after this one.
        if (! $lead->owner?->active) {
            self::assign($lead, $by->id);
        }
    }

    /** Move forward to booked or won when a document says so, never backwards. */
    public static function reach(Lead $lead, string $kind): void
    {
        $order = ['open' => 0, 'lost' => 0, 'booked' => 1, 'won' => 2];
        if ($order[$lead->stage->kind] < $order[$kind]) {
            self::moveTo($lead, self::stage($kind));
        }
    }

    public static function assign(Lead $lead, ?int $userId): void
    {
        if ($lead->owner_id === $userId) {
            return;
        }
        DB::transaction(function () use ($lead, $userId) {
            $old = $lead->owner_id;
            $lead->update(['owner_id' => $userId]);
            $lead->load('owner');
            // Open tasks follow the lead to its new owner.
            if ($userId && $old) {
                Task::where(['lead_id' => $lead->id, 'assignee_id' => $old, 'status' => 'pending'])->update(['assignee_id' => $userId]);
            }
            $lead->log('owner', $userId ? 'Assigned to '.$lead->owner->name : 'Owner removed');
        });
    }

    /** 0 to 100, from recent contact and how complete the move details are. */
    public static function score(Lead $lead): array
    {
        $parts = [
            ['Pickup and drop city known', 15, $lead->pickup_city && $lead->drop_city],
            ['Move date known', 15, (bool) $lead->move_date],
            ['Home size or survey done', 10, $lead->home_size || $lead->surveys()->where('status', 'done')->exists()],
            ['Customer answered a call', 20, $lead->calls()->where('outcome', 'connected')->exists()],
            ['Showed interest on a call', 15, $lead->calls()->where('result', 'interested')->exists()],
            ['Quotation opened by the customer', 15, $lead->quotations()->whereNotNull('viewed_at')->exists()],
            ['Contact in the last 3 days', 10, $lead->activities()->whereIn('type', ['call', 'note', 'quotation'])->where('created_at', '>', now()->subDays(3))->exists()],
        ];

        return ['value' => array_sum(array_map(fn ($p) => $p[2] ? $p[1] : 0, $parts)),
            'parts' => array_map(fn ($p) => ['label' => $p[0], 'points' => $p[1], 'met' => (bool) $p[2]], $parts)];
    }
}
