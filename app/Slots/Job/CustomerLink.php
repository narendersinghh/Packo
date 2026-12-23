<?php

namespace App\Slots\Job;

use App\Models\Feedback;
use App\Models\Move;
use App\Models\MoveLink;

class CustomerLink
{
    public static function data(Move $move): ?array
    {
        $links = MoveLink::where(['move_id' => $move->id, 'kind' => 'track'])->latest('id')->get();
        $last = $links->first();
        $end = collect([today(), $move->loading_date, $move->delivery_date])->filter()->max()->copy()->addDays(60);

        return ['on' => (bool) $last?->active, 'expires_on' => ($last->expires_at ?? $end)->toDateString(), 'expired' => (bool) $last?->expires_at->isPast(), 'opened_at' => $links->max('last_opened_at')?->toIso8601String(),
            'shares' => $last->shares ?? array_keys(MoveLink::SHARES), 'choices' => MoveLink::SHARES, 'feedback' => Feedback::where('move_id', $move->id)->first(['id', 'rating', 'comment', 'created_at'])];
    }
}
