<?php

namespace App\Slots\Job;

use App\Models\Move;
use App\Models\MoveLink;

class CrewLinks
{
    public static function data(Move $move): ?array
    {
        $links = MoveLink::where(['move_id' => $move->id, 'kind' => 'crew'])->latest('id')->limit(20)->get()->each->setRelation('move', $move);

        return ['over' => in_array($move->status, ['closed', 'cancelled'], true), 'links' => $links->map(fn ($l) => $l->only('id', 'person') + ['state' => $l->state(), 'from' => $l->window()[0]->toDateString(), 'to' => $l->window()[1]->toDateString(), 'opened_at' => $l->last_opened_at?->toIso8601String()])];
    }
}
