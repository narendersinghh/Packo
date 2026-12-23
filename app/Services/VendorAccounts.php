<?php

namespace App\Services;

use App\Models\Move;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCharge;
use App\Models\VendorPayment;
use App\Support\India;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the company owes its vendors. Money a driver paid to a vendor on the way is a trip expense of the kind "vendor";
 * it counts as paid here, so it never has to be typed twice.
 */
class VendorAccounts
{
    public static function charges(): Builder
    {
        return VendorCharge::whereNull('voided_at');
    }

    public static function payments(): Builder
    {
        return VendorPayment::whereNull('voided_at');
    }

    public static function paidOnTrips(): Builder
    {
        return TripExpense::where(['kind' => 'vendor', 'status' => 'approved'])->whereNotNull('vendor_id');
    }

    /**
     * Owed, paid and remaining, grouped by vendor_id or by move_id.
     *
     * @return Collection<int, array{owed: int, paid: int, left: int}> keyed by the group; 0 stands for "no job"
     */
    public static function totals(string $by, ?callable $limit = null): Collection
    {
        $sum = fn (Builder $q) => ($limit ? $q->tap($limit) : $q)->toBase()->selectRaw("coalesce({$by}, 0) as id, sum(amount_paise) as amount")->groupBy($by)->pluck('amount', 'id');
        [$owed, $paid, $trips] = [$sum(self::charges()), $sum(self::payments()), $sum(self::paidOnTrips())];

        return $owed->keys()->merge($paid->keys())->merge($trips->keys())->unique()->mapWithKeys(function ($id) use ($owed, $paid, $trips) {
            $out = ['owed' => (int) ($owed[$id] ?? 0), 'paid' => (int) ($paid[$id] ?? 0) + (int) ($trips[$id] ?? 0)];

            return [(int) $id => $out + ['left' => $out['owed'] - $out['paid']]];
        });
    }

    /** What is still to be paid to this vendor for one job. */
    public static function left(int $vendor, int $move): int
    {
        return self::totals('vendor_id', fn ($q) => $q->where(['vendor_id' => $vendor, 'move_id' => $move]))[$vendor]['left'] ?? 0;
    }

    public static function pay(Vendor $vendor, array $data, User $user): VendorPayment
    {
        return DB::transaction(function () use ($vendor, $data, $user) {
            // One payment to a vendor at a time, so two people cannot both pay the same balance.
            Vendor::lockForUpdate()->findOrFail($vendor->id);
            if (! empty($data['move_id']) && $data['amount_paise'] > ($left = self::left($vendor->id, $data['move_id']))) {
                throw ValidationException::withMessages(['amount_paise' => 'Only '.India::money(max(0, $left)).' is left to pay for this job. Add the extra cost to the job first, or pay without choosing a job.']);
            }

            return VendorPayment::create([...$data, 'vendor_id' => $vendor->id, 'recorded_by' => $user->id]);
        }, 3);
    }

    /** One row for each vendor on a job. */
    public static function onJob(Move $move): array
    {
        $totals = self::totals('vendor_id', fn ($q) => $q->where('move_id', $move->id));

        return Vendor::whereKey($totals->keys())->orderBy('name')->get()->map(fn ($v) => [...$v->only('id', 'name', 'kind', 'phone'), ...$totals[$v->id]])->all();
    }
}
