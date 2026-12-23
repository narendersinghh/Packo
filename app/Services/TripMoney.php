<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Move;
use App\Models\Task;
use App\Models\TripAdvance;
use App\Models\TripExpense;
use App\Models\TripSettlement;
use App\Models\User;
use App\Models\Worker;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Expenses on a trip, and the money a driver takes along. Every change locks the job first, so a settlement always adds up. */
class TripMoney
{
    /** Until the company sets its own amount: 2,000 rupees. */
    private const LIMIT = 200000;

    public static function limit(): int
    {
        return (int) (app(Tenant::class)->company()->setting('operations.expense_limit_paise') ?? self::LIMIT);
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function on(int $moveId, callable $work): mixed
    {
        return DB::transaction(fn () => $work(Move::lockForUpdate()->findOrFail($moveId)), 3);
    }

    public static function label(TripExpense $e): string
    {
        return TripExpense::KINDS[$e->kind].' '.India::money($e->amount_paise);
    }

    /** The task that asks a manager to decide. It closes by itself once the expense is decided. */
    private static function question(Move $move, TripExpense $e): string
    {
        return "Approve expense {$e->id} on {$move->number}: ".self::label($e);
    }

    private static function answered(Move $move, TripExpense $e): void
    {
        Task::where(['lead_id' => $move->lead_id, 'status' => 'pending', 'title' => self::question($move, $e)])->update(['status' => 'done', 'completed_at' => now()]);
    }

    public static function spend(Move $move, array $data, User $user): TripExpense
    {
        return self::on($move->id, function (Move $move) use ($data, $user) {
            $waits = ! $user->seesAll() && $data['amount_paise'] > self::limit();
            $expense = TripExpense::create([...$data, 'move_id' => $move->id, 'recorded_by' => $user->id, 'status' => $waits ? 'pending' : 'approved',
                ...($waits ? [] : ['decided_by' => $user->seesAll() ? $user->id : null, 'decided_at' => now()])]);
            if ($waits && ($who = OperationsReminders::person())) {
                Task::create(['lead_id' => $move->lead_id, 'assignee_id' => $who->id, 'created_by' => $user->id, 'title' => self::question($move, $expense), 'type' => 'Payment', 'priority' => 'high', 'due_at' => now()->addHours(4)]);
            }
            AuditLog::record($waits ? 'asked approval for expense' : 'added expense', $move, null, "{$move->number}: ".self::label($expense));

            return $expense;
        });
    }

    public static function decide(TripExpense $expense, bool $yes, ?string $note, User $user): void
    {
        self::on($expense->move_id, function (Move $move) use ($expense, $yes, $note, $user) {
            $expense = TripExpense::lockForUpdate()->findOrFail($expense->id);
            if ($expense->status !== 'pending') {
                self::fail('expense', 'Someone already decided on this expense.');
            }
            $expense->update(['status' => $yes ? 'approved' : 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note]);
            self::answered($move, $expense);
            AuditLog::record($yes ? 'approved expense' : 'refused expense', $move, null, "{$move->number}: ".self::label($expense));
        });
    }

    public static function cancel(TripExpense $expense, User $user): void
    {
        self::on($expense->move_id, function (Move $move) use ($expense, $user) {
            $expense = TripExpense::lockForUpdate()->findOrFail($expense->id);
            abort_unless($user->seesAll() || ($expense->recorded_by === $user->id && $expense->status === 'pending'), 403, 'Only a manager can cancel an approved expense.');
            abort_if($expense->trip_settlement_id !== null, 409, 'This expense is part of a settled trip. Undo the settlement first.');
            abort_unless(in_array($expense->status, ['pending', 'approved'], true), 409, 'This expense does not count any more.');
            $expense->update(['status' => 'cancelled', 'decided_by' => $user->id, 'decided_at' => now()]);
            self::answered($move, $expense);
            AuditLog::record('cancelled expense', $move, null, "{$move->number}: ".self::label($expense));
        });
    }

    public static function advance(Move $move, array $data, User $user): TripAdvance
    {
        return self::on($move->id, function (Move $move) use ($data, $user) {
            $advance = TripAdvance::create([...$data, 'move_id' => $move->id, 'recorded_by' => $user->id]);
            AuditLog::record('gave trip advance', $move, null, "{$move->number}: ".India::money($advance->amount_paise).' to '.Worker::find($advance->worker_id)->name);

            return $advance;
        });
    }

    public static function cancelAdvance(TripAdvance $advance, User $user): void
    {
        self::on($advance->move_id, function (Move $move) use ($advance, $user) {
            $advance = TripAdvance::lockForUpdate()->findOrFail($advance->id);
            abort_if($advance->trip_settlement_id !== null, 409, 'This advance is part of a settled trip. Undo the settlement first.');
            abort_if($advance->voided_at !== null, 409, 'This advance is already cancelled.');
            $advance->update(['voided_at' => now(), 'voided_by' => $user->id]);
            AuditLog::record('cancelled trip advance', $move, null, "{$move->number}: ".India::money($advance->amount_paise));
        });
    }

    /** Advances and spending of each person that are not settled yet. */
    public static function balances(Move $move): array
    {
        $given = TripAdvance::where('move_id', $move->id)->whereNull('voided_at')->whereNull('trip_settlement_id')->toBase()->selectRaw('worker_id, sum(amount_paise) as amount')->groupBy('worker_id')->pluck('amount', 'worker_id');
        $spent = TripExpense::where('move_id', $move->id)->whereNotNull('worker_id')->whereNull('trip_settlement_id')->whereIn('status', ['approved', 'pending'])->toBase()
            ->selectRaw("worker_id, sum(case when status = 'approved' then amount_paise else 0 end) as amount, sum(case when status = 'pending' then amount_paise else 0 end) as waiting")->groupBy('worker_id')->get()->keyBy('worker_id');

        return Worker::whereKey($given->keys()->merge($spent->keys())->unique())->orderBy('name')->get(['id', 'name'])->map(fn ($w) => [
            'worker_id' => $w->id, 'name' => $w->name, 'advance' => $a = (int) ($given[$w->id] ?? 0), 'spent' => $s = (int) ($spent[$w->id]->amount ?? 0),
            'waiting' => (int) ($spent[$w->id]->waiting ?? 0), 'balance' => $a - $s,
        ])->all();
    }

    public static function settle(Move $move, array $data, User $user): TripSettlement
    {
        return self::on($move->id, function (Move $move) use ($data, $user) {
            $now = collect(self::balances($move))->firstWhere('worker_id', (int) $data['worker_id']) ?? self::fail('worker_id', 'There is nothing to settle for this person.');
            if ($now['waiting']) {
                self::fail('worker_id', 'An expense of '.India::money($now['waiting']).' is still waiting for approval. Decide on it first.');
            }
            if ($now['balance'] !== (int) $data['balance_paise']) {
                self::fail('worker_id', 'The amounts changed while you had this open. Close it and check the new balance.');
            }
            $settlement = TripSettlement::create(['move_id' => $move->id, 'worker_id' => $now['worker_id'], 'advance_paise' => $now['advance'], 'expense_paise' => $now['spent'], 'balance_paise' => $now['balance'],
                'mode' => $now['balance'] ? $data['mode'] : null, 'settled_on' => $data['settled_on'], 'notes' => $data['notes'] ?? null, 'settled_by' => $user->id]);
            TripAdvance::where(['move_id' => $move->id, 'worker_id' => $now['worker_id']])->whereNull('voided_at')->whereNull('trip_settlement_id')->update(['trip_settlement_id' => $settlement->id]);
            TripExpense::where(['move_id' => $move->id, 'worker_id' => $now['worker_id'], 'status' => 'approved'])->whereNull('trip_settlement_id')->update(['trip_settlement_id' => $settlement->id]);
            AuditLog::record('settled trip', $move, null, "{$move->number}: {$now['name']}, balance ".India::money($now['balance']));

            return $settlement;
        });
    }

    /** Opens the settled amounts again, for example when a bill was forgotten. */
    public static function undo(TripSettlement $settlement): void
    {
        self::on($settlement->move_id, function (Move $move) use ($settlement) {
            AuditLog::record('undid trip settlement', $move, null, "{$move->number}: balance ".India::money($settlement->balance_paise));
            TripAdvance::where('trip_settlement_id', $settlement->id)->update(['trip_settlement_id' => null]);
            TripExpense::where('trip_settlement_id', $settlement->id)->update(['trip_settlement_id' => null]);
            $settlement->delete();
        });
    }
}
