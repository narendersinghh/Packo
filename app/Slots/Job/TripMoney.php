<?php

namespace App\Slots\Job;

use App\Models\JobWorker;
use App\Models\Move;
use App\Models\TripAdvance;
use App\Models\TripExpense;
use App\Models\TripSettlement;
use App\Models\Vendor;
use App\Models\Worker;
use App\Services\TripMoney as Money;

class TripMoney
{
    public static function data(Move $move): array
    {
        $manage = auth()->user()->seesAll();
        $expenses = TripExpense::where('move_id', $move->id)->when(! $manage, fn ($q) => $q->where('kind', '!=', 'vendor'))->with(['worker:id,name', 'vendor:id,name', 'recorder:id,name'])->latest('spent_on')->latest('id')->get();
        $advances = TripAdvance::where('move_id', $move->id)->whereNull('voided_at')->with('worker:id,name')->latest('given_on')->latest('id')->get();

        return [
            'kinds' => $manage ? TripExpense::KINDS : array_diff_key(TripExpense::KINDS, ['vendor' => 1]), 'limit' => Money::limit(), 'expenses' => $expenses,
            'advances' => $advances->map(fn ($a) => $a->only('id', 'amount_paise', 'mode', 'notes', 'trip_settlement_id') + ['given_on' => $a->given_on->toDateString(), 'name' => $a->worker->name]),
            'balances' => Money::balances($move),
            'settlements' => TripSettlement::where('move_id', $move->id)->with('worker:id,name')->latest('id')->get()->map(fn ($s) => $s->only('id', 'advance_paise', 'expense_paise', 'balance_paise', 'mode', 'notes') + ['settled_on' => $s->settled_on->toDateString(), 'name' => $s->worker->name]),
            // People on this job, and anyone who already took money for it.
            'people' => Worker::where(fn ($q) => $q->whereIn('id', JobWorker::where('move_id', $move->id)->select('worker_id'))->orWhereIn('id', $advances->pluck('worker_id')))->orderBy('name')->get(['id', 'name', 'role']),
            'vendors' => $manage ? Vendor::where('active', true)->orderBy('name')->get(['id', 'name']) : [],
        ];
    }
}
