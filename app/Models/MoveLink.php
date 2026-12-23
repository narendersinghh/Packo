<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** A private link to one job: "track" for the customer, "crew" for the driver or supervisor. Only the hash of the link is kept. */
class MoveLink extends Record
{
    use Audited;

    public const SHARES = ['quotation' => 'Quotation', 'invoice' => 'Invoices', 'receipt' => 'Receipts', 'lr' => 'LR (bilty)', 'packing' => 'Packing list', 'risk' => 'Transit risk declaration', 'proof' => 'Delivery proof'];

    private const TRIES = 5;

    private const TRIES_IN_ALL = 15;

    protected $hidden = ['token_hash', 'pin_hash', 'pin_tries', 'locked_until', 'last_opened_at'];

    protected $casts = ['shares' => 'array', 'active' => 'boolean', 'expires_at' => 'datetime', 'locked_until' => 'datetime', 'last_opened_at' => 'datetime'];

    public function move(): BelongsTo
    {
        return $this->belongsTo(Move::class);
    }

    public function auditName(): ?string
    {
        return ($this->kind === 'crew' ? 'Crew link' : 'Customer link').' for '.$this->move?->number;
    }

    /** @return array{0: self, 1: string, 2: ?string} the link, its address and the PIN. Address and PIN cannot be read again later. */
    public static function make(Move $move, string $kind, array $data = []): array
    {
        $token = Str::random(48);
        $pin = $kind === 'crew' ? sprintf('%04d', random_int(0, 9999)) : null;
        $link = self::create([...$data, 'move_id' => $move->id, 'kind' => $kind, 'token_hash' => hash('sha256', $token), 'pin_hash' => $pin === null ? null : Hash::make($pin), 'created_by' => auth()->id()]);

        return [$link, url(($kind === 'crew' ? 'crew/' : 'track/').$token), $pin];
    }

    /** Finds the job behind an address and works for its company from here on. */
    public static function open(string $token, string $kind): self
    {
        $link = self::withoutGlobalScope('company')->where(['token_hash' => hash('sha256', $token), 'kind' => $kind])->with('company')->firstOrFail();
        app(Tenant::class)->set($link->company);
        abort_unless($link->move?->lead, 404);

        return $link;
    }

    /** The days on which a crew link works. They follow the dates of the job. */
    public function window(): array
    {
        $move = $this->move;
        $dates = collect([$move->packing_date, $move->loading_date, $move->delivery_date])->filter();
        $from = ($dates->min() ?? $this->created_at)->copy()->subDay()->startOfDay();
        $to = match (true) {
            (bool) $move->delivered_at => $move->delivered_at->copy()->addDays(2),
            // Trucks run late, so the driver can still finish a few days after the plan.
            (bool) $move->delivery_date => $move->delivery_date->copy()->addDays(7),
            default => collect([$dates->max(), $this->created_at])->filter()->max()->copy()->addDays(15),
        };

        return [$from, Carbon::parse(min($to->endOfDay(), $this->expires_at))];
    }

    /** ok, early or ended. */
    public function state(): string
    {
        if (! $this->active || $this->expires_at->isPast()) {
            return 'ended';
        }
        if ($this->kind === 'track') {
            return 'ok';
        }
        [$from, $to] = $this->window();

        return match (true) {
            in_array($this->move->status, ['closed', 'cancelled'], true), $to->isPast() => 'ended', $from->isFuture() => 'early', default => 'ok'
        };
    }

    /** Proof, kept in a cookie, that this phone gave the PIN. A new PIN or another link makes it useless. */
    public function pass(): string
    {
        return hash_hmac('sha256', $this->id.'|'.$this->pin_hash, (string) config('app.key'));
    }

    /** ok, wrong, locked or off. Five wrong PINs mean a wait of 15 minutes; fifteen switch the link off. */
    public function tryPin(string $pin): string
    {
        return DB::transaction(function () use ($pin) {
            $link = self::lockForUpdate()->findOrFail($this->id);
            $save = fn (array $row) => self::whereKey($link->id)->toBase()->update($row);
            if (! $link->active) {
                return 'off';
            }
            if ($link->locked_until?->isFuture()) {
                return 'locked';
            }
            if (Hash::check($pin, $link->pin_hash)) {
                $save(['pin_tries' => 0, 'locked_until' => null]);

                return 'ok';
            }
            $tries = $link->pin_tries + 1;
            $save(['pin_tries' => $tries, 'locked_until' => $tries % self::TRIES === 0 ? now()->addMinutes(15) : null]);
            if ($tries >= self::TRIES_IN_ALL) {
                $link->update(['active' => false]);
                $link->move->lead->log('job', 'Crew link for '.$link->move->number.' was switched off after too many wrong PINs');

                return 'off';
            }

            return $tries % self::TRIES === 0 ? 'locked' : 'wrong';
        });
    }

    public function opened(): void
    {
        self::whereKey($this->id)->toBase()->update(['last_opened_at' => now()]);
    }
}
