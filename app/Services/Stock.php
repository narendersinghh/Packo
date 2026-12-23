<?php

namespace App\Services;

use App\Models\MaterialEntry;
use App\Models\MaterialItem;
use App\Models\Move;
use App\Models\Task;
use App\Models\User;
use App\Models\VendorCharge;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Packing material. The store keeps a quantity and what it cost. Material taken for a job carries its share of that cost
 * to the job, and what comes back takes it off again. Buying is never a job cost by itself, so the cost counts once.
 */
class Stock
{
    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function on(int $item, callable $work): mixed
    {
        return DB::transaction(fn () => $work(MaterialItem::lockForUpdate()->findOrFail($item)), 3);
    }

    private static function add(MaterialItem $item, array $entry): MaterialEntry
    {
        $row = MaterialEntry::create([...$entry, 'material_item_id' => $item->id, 'user_id' => auth()->id()]);
        self::change($item, $row->qty, $row->value_paise);

        return $row;
    }

    private static function change(MaterialItem $item, float $qty, int $value): void
    {
        $item->fill(['stock_qty' => round($item->stock_qty + $qty, 2), 'stock_value_paise' => max(0, $item->stock_value_paise + $value)]);
        if ($item->stock_qty > $item->low_stock) {
            $item->low_told_at = null;
        } elseif ($qty < 0 && $item->low_stock > 0 && ! $item->low_told_at && ($who = OperationsReminders::person())) {
            $item->low_told_at = now();
            Task::create(['assignee_id' => $who->id, 'title' => "Buy {$item->name}: ".($item->stock_qty + 0)." {$item->unit} left", 'type' => 'Other', 'priority' => 'high', 'due_at' => now()->addHours(4)]);
        }
        $item->save();
    }

    /** The cost of this many from the store. The last ones take whatever value is left, so no paisa is lost. */
    private static function share(int $value, float $of, float $qty): int
    {
        return $qty >= $of ? $value : (int) round($value * $qty / $of);
    }

    /** Pass owed_to when the vendor is paid later. That adds the amount to what the company owes, without a job. */
    public static function buy(MaterialItem $item, array $data, User $user): MaterialEntry
    {
        return self::on($item->id, function (MaterialItem $item) use ($data, $user) {
            $entry = self::add($item, ['kind' => 'purchase', 'qty' => $data['qty'], 'value_paise' => $data['cost_paise'], 'vendor_id' => $data['vendor_id'] ?? null, 'bill_number' => $data['bill_number'] ?? null,
                'entry_date' => $data['entry_date'], 'notes' => $data['notes'] ?? null, 'request_key' => $data['request_key'] ?? null]);
            if (! empty($data['vendor_id']) && ! empty($data['owed']) && $data['cost_paise'] > 0) {
                VendorCharge::create(['vendor_id' => $data['vendor_id'], 'material_entry_id' => $entry->id, 'description' => "{$item->name}, ".($data['qty'] + 0)." {$item->unit}", 'amount_paise' => $data['cost_paise'],
                    'bill_number' => $data['bill_number'] ?? null, 'charged_on' => $data['entry_date'], 'recorded_by' => $user->id]);
            }

            return $entry;
        });
    }

    public static function cancelPurchase(MaterialEntry $entry, string $reason, User $user): void
    {
        self::on($entry->material_item_id, function (MaterialItem $item) use ($entry, $reason, $user) {
            $entry = MaterialEntry::lockForUpdate()->findOrFail($entry->id);
            abort_unless($entry->kind === 'purchase' && ! $entry->voided_at, 409, 'Only a purchase can be cancelled. Use a stock count to correct the quantity.');
            if ($entry->qty > $item->stock_qty || $entry->value_paise > $item->stock_value_paise) {
                self::fail('reason', 'Some of this purchase is already used. Use a stock count to correct the quantity.');
            }
            $entry->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
            VendorCharge::where('material_entry_id', $entry->id)->whereNull('voided_at')->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => 'Purchase cancelled: '.mb_substr($reason, 0, 170)]);
            self::change($item, -$entry->qty, -$entry->value_paise);
        });
    }

    /** The real quantity after counting. The difference is not charged to any job. */
    public static function count(MaterialItem $item, float $real, string $why): void
    {
        self::on($item->id, function (MaterialItem $item) use ($real, $why) {
            $change = round($real - $item->stock_qty, 2);
            if ($change == 0) {
                return;
            }
            $value = $change < 0 ? -self::share($item->stock_value_paise, $item->stock_qty, -$change) : ($item->stock_qty > 0 ? (int) round($item->stock_value_paise * $change / $item->stock_qty) : 0);
            self::add($item, ['kind' => 'count', 'qty' => $change, 'value_paise' => $value, 'entry_date' => today(), 'notes' => $why]);
        });
    }

    /** What a job has now: [item id => [qty, value]]. */
    public static function onJob(Move $move): array
    {
        return MaterialEntry::where('move_id', $move->id)->whereNull('voided_at')->toBase()->selectRaw('material_item_id as id, -sum(qty) as qty, -sum(value_paise) as value')->groupBy('material_item_id')->get()
            ->mapWithKeys(fn ($r) => [$r->id => ['qty' => (float) $r->qty, 'value' => (int) $r->value]])->all();
    }

    /** @param  array<int, array{item_id: int, qty: float}>  $lines */
    public static function forJob(Move $move, string $kind, array $lines, string $date, ?string $key): void
    {
        DB::transaction(function () use ($move, $kind, $lines, $date, $key) {
            // Always in the same order, so two people taking the same things do not block each other.
            usort($lines, fn ($a, $b) => $a['item_id'] <=> $b['item_id']);
            foreach ($lines as $n => $line) {
                self::on($line['item_id'], function (MaterialItem $item) use ($move, $kind, $line, $date, $key, $n) {
                    $qty = round((float) $line['qty'], 2);
                    if ($kind === 'issue') {
                        if ($qty > $item->stock_qty) {
                            self::fail('lines', 'Only '.($item->stock_qty + 0)." {$item->unit} of {$item->name} in the store.");
                        }
                        $value = -self::share($item->stock_value_paise, $item->stock_qty, $qty);
                    } else {
                        $have = self::onJob($move)[$item->id] ?? ['qty' => 0.0, 'value' => 0];
                        if ($qty > $have['qty']) {
                            self::fail('lines', 'This job has only '.($have['qty'] + 0)." {$item->unit} of {$item->name}.");
                        }
                        $value = self::share($have['value'], $have['qty'], $qty);
                    }
                    self::add($item, ['kind' => $kind, 'qty' => $kind === 'issue' ? -$qty : $qty, 'value_paise' => $value, 'move_id' => $move->id, 'entry_date' => $date, 'request_key' => $key ? "{$key}:{$n}" : null]);
                });
            }
        }, 3);
    }
}
