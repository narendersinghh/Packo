<?php

namespace App\Services;

use App\Jobs\SendWhatsApp;
use App\Models\Lead;
use App\Models\WaCampaign;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Models\WaRecipient;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WhatsAppCampaigns
{
    public const MAX = 10000;

    public const PRICES = ['marketing', 'utility', 'service'];

    /** Failures where a second message would be wrong: it may have arrived, or the customer or Meta said no for good. */
    private const NO_RETRY = [WhatsApp::UNSURE, 131050, 130403, 131021];

    /** Prices that the admin entered, in paise for 1,000 messages, because one message costs less than a rupee. */
    public static function prices(): array
    {
        return array_map(intval(...), array_intersect_key(app(Tenant::class)->company()->setting('whatsapp_prices') ?? [], array_flip(self::PRICES)));
    }

    public static function price(?string $group, array $prices): ?int
    {
        $group = strtolower((string) $group);

        return $prices[match (true) {
            str_contains($group, 'marketing') => 'marketing', str_contains($group, 'service') => 'service', default => 'utility'
        }] ?? null;
    }

    private static function leads(array $f): Builder
    {
        return Lead::query()
            ->when($f['stages'] ?? [], fn ($q, $v) => $q->whereIn('stage_id', $v))->when($f['sources'] ?? [], fn ($q, $v) => $q->whereIn('source_id', $v))
            ->when($f['owners'] ?? [], fn ($q, $v) => $q->whereIn('owner_id', $v))->when($f['sizes'] ?? [], fn ($q, $v) => $q->whereIn('home_size', $v))
            ->when($f['created_from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))->when($f['created_to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', date('Y-m-d', strtotime($v.' +1 day'))))
            ->when($f['move_from'] ?? null, fn ($q, $v) => $q->where('move_date', '>=', $v))->when($f['move_to'] ?? null, fn ($q, $v) => $q->where('move_date', '<=', $v))
            ->when($f['city'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('pickup_city', $v)->orWhere('drop_city', $v)))
            ->when($f['tag'] ?? null, fn ($q, $v) => $q->whereJsonContains('tags', $v));
    }

    /** Write the list of recipients of a draft, with the reason for everyone who is left out. */
    public static function build(WaCampaign $campaign): void
    {
        $f = $campaign->filters;
        $total = self::leads($f)->count();
        if ($total > self::MAX) {
            throw ValidationException::withMessages(['filters' => 'These filters find '.number_format($total).' leads. A campaign can have at most '.number_format(self::MAX).', so choose fewer.']);
        }
        $template = $campaign->template()->firstOrFail();
        $refused = Lead::where('do_not_call', true)->pluck('phone_key')->flip();
        $chats = WaChat::whereNotNull('phone')->where(fn ($q) => $q->whereNotNull('opted_out_at')->orWhereNotNull('marketing_stopped_at'))->get(['phone', 'opted_out_at', 'marketing_stopped_at'])->keyBy('phone');
        $days = (int) ($f['quiet_days'] ?? 0);
        $recent = $days ? WaRecipient::where('status', 'sent')->where('updated_at', '>', now()->subDays($days))->where('campaign_id', '!=', $campaign->id)->whereNotNull('phone')->distinct()->pluck('phone')->flip() : collect();
        $seen = [];
        DB::transaction(function () use ($campaign, $f, $template, $refused, $chats, $recent, $days, &$seen) {
            abort_unless(WaCampaign::lockForUpdate()->findOrFail($campaign->id)->status === 'draft', 409, 'This campaign has already started.');
            $campaign->recipients()->delete();
            self::leads($f)->with('owner:id,name')->lazyById(500)->chunk(500)->each(function ($leads) use ($campaign, $template, $refused, $chats, $recent, $days, &$seen) {
                $rows = [];
                foreach ($leads as $lead) {
                    $phone = WhatsApp::phone($lead->phone);
                    $reason = match (true) {
                        ! $phone => 'The phone number does not work for WhatsApp',
                        isset($refused[$lead->phone_key]) => 'Asked not to be contacted',
                        $chats->get($phone)?->opted_out_at !== null => 'Sent STOP',
                        $template->category === 'MARKETING' && $chats->get($phone)?->marketing_stopped_at !== null => 'Stopped offers in WhatsApp',
                        isset($seen[$phone]) => 'Same phone number as another lead in this list',
                        isset($recent[$phone]) => "Got a campaign in the last {$days} days",
                        ($missing = $template->values($lead)['missing']) !== [] => 'Not on the lead: '.implode(', ', $missing),
                        default => null,
                    };
                    if (! $reason) {
                        $seen[$phone] = true;
                    }
                    $rows[] = ['company_id' => $campaign->company_id, 'campaign_id' => $campaign->id, 'lead_id' => $lead->id, 'phone' => $phone, 'status' => $reason ? 'left_out' : 'waiting', 'reason' => $reason ? mb_substr($reason, 0, 300) : null, 'created_at' => now(), 'updated_at' => now()];
                }
                WaRecipient::insert($rows);
            });
        });
    }

    /** Send now, or at the planned time. */
    public static function start(WaCampaign $campaign, ?string $at): void
    {
        if (! WhatsApp::connected()) {
            throw ValidationException::withMessages(['campaign' => 'WhatsApp is not connected yet. An admin can connect it on the Connections page.']);
        }
        if ($problem = $campaign->template()->firstOrFail()->problem()) {
            throw ValidationException::withMessages(['campaign' => $problem]);
        }
        DB::transaction(function () use ($campaign, $at) {
            $c = WaCampaign::lockForUpdate()->findOrFail($campaign->id);
            abort_unless(in_array($c->status, ['draft', 'scheduled', 'paused'], true), 409, 'This campaign cannot be started now.');
            if (! $c->recipients()->where('status', 'waiting')->exists()) {
                throw ValidationException::withMessages(['campaign' => 'Nobody is left to send this to.']);
            }
            $c->update(['status' => $at ? 'scheduled' : 'running', 'scheduled_at' => $at, 'note' => null, 'rates' => $c->started_at ? $c->rates : self::prices(), 'started_at' => $c->started_at ?? ($at ? null : now()), 'finished_at' => null]);
        });
    }

    /** Send the next few. Called every minute; a second call within the same minute does nothing. */
    public static function batch(int $id): void
    {
        $ids = DB::transaction(function () use ($id) {
            $c = WaCampaign::lockForUpdate()->find($id);
            if ($c?->status === 'scheduled' && $c->scheduled_at?->lte(now())) {
                $c->update(['status' => 'running', 'started_at' => $c->started_at ?? now(), 'rates' => $c->rates ?? self::prices()]);
            }
            if ($c?->status !== 'running' || $c->last_batch_at?->gt(now()->subSeconds(50))) {
                return [];
            }
            $ids = $c->recipients()->where('status', 'waiting')->orderBy('id')->limit($c->per_minute)->pluck('id')->all();
            $c->update($ids ? ['last_batch_at' => now()] : ['status' => 'done', 'finished_at' => now()]);

            return [$c->per_minute, $ids];
        });
        [$speed, $rows] = $ids ?: [1, []];
        foreach ($rows as $i => $row) {
            DB::transaction(function () use ($id, $row, $i, $speed) {
                // Someone may press Pause in the middle of a batch.
                $c = WaCampaign::lockForUpdate()->with('template')->find($id);
                $r = WaRecipient::lockForUpdate()->with('lead')->find($row);
                if ($c?->status !== 'running' || $r?->status !== 'waiting') {
                    return;
                }
                if (! $r->lead) {
                    $r->update(['status' => 'failed', 'reason' => 'The lead was deleted']);

                    return;
                }
                try {
                    // Spread over the minute, so the number does not look like a machine that spams.
                    $m = WhatsApp::sendTemplate($r->lead, $c->template, [], 'campaign', intdiv($i * 60, $speed));
                    $r->update(['status' => 'sent', 'message_id' => $m->id, 'reason' => null]);
                } catch (ValidationException $e) {
                    $r->update(['status' => 'failed', 'reason' => mb_substr($e->getMessage(), 0, 300)]);
                }
            });
        }
    }

    /** @return array{0: int, 1: int} how many are tried again, and how many failed ones are not */
    public static function retry(WaCampaign $campaign): array
    {
        return DB::transaction(function () use ($campaign) {
            $c = WaCampaign::lockForUpdate()->findOrFail($campaign->id);
            abort_unless(in_array($c->status, ['running', 'paused', 'done', 'stopped'], true), 409, 'This campaign has not started yet.');
            $failed = fn () => $c->recipients()->where(fn ($q) => $q->where('status', 'failed')->orWhereHas('message', fn ($m) => $m->where('status', 'failed')));
            $all = $failed()->count();
            $n = $failed()->where(fn ($q) => $q->where('status', 'failed')->orWhereHas('message', fn ($m) => $m->where(fn ($m) => $m->whereNull('error_code')->orWhereNotIn('error_code', self::NO_RETRY))))
                ->update(['status' => 'waiting', 'message_id' => null, 'reason' => null]);
            if ($n) {
                $c->update(['status' => 'running', 'note' => null, 'finished_at' => null]);
            }

            return [$n, $all - $n];
        });
    }

    /** Recipients of several campaigns, counted by what became of them. */
    public static function counts(array $ids): array
    {
        $rows = WaRecipient::query()->leftJoin('wa_messages as m', 'm.id', '=', 'wa_recipients.message_id')->whereIn('campaign_id', $ids)->toBase()
            ->selectRaw("campaign_id, case when m.status is null then wa_recipients.status when m.status = 'sending' then 'queued' else m.status end as state, m.billed, m.price_group, count(*) as n")
            ->groupBy('campaign_id', 'state', 'm.billed', 'm.price_group')->get();
        $all = [];
        foreach ($rows as $r) {
            $all[$r->campaign_id]['states'][$r->state] = ($all[$r->campaign_id]['states'][$r->state] ?? 0) + (int) $r->n;
            if ($r->billed) {
                $all[$r->campaign_id]['billed'][$r->price_group ?? ''] = ($all[$r->campaign_id]['billed'][$r->price_group ?? ''] ?? 0) + (int) $r->n;
            }
        }

        return $all;
    }

    /** Estimated and actual cost in paise. Null when the admin has not entered the price. */
    public static function cost(WaCampaign $c, array $counts): array
    {
        $prices = $c->rates ?: self::prices();
        $states = $counts['states'] ?? [];
        $price = self::price($c->template->category, $prices);
        $actual = 0;
        foreach ($counts['billed'] ?? [] as $group => $n) {
            $p = self::price($group ?: $c->template->category, $prices);
            $actual = $p === null || $actual === null ? null : $actual + $n * $p;
        }

        return ['estimate' => $price === null ? null : (int) round((array_sum($states) - ($states['left_out'] ?? 0)) * $price / 1000), 'actual' => $actual === null ? null : (int) round($actual / 1000)];
    }

    /** Messages whose job got lost, for example when the server stopped at the wrong moment. A second job for the same message does no harm. */
    public static function rescue(): void
    {
        WaMessage::where('status', 'queued')->where('updated_at', '<', now()->subMinutes(45))->orderBy('id')->limit(500)->get()->each(function (WaMessage $m) {
            $m->touch();
            SendWhatsApp::dispatch($m->id);
        });
    }
}
