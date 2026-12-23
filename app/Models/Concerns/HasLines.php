<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\DocumentLine;
use App\Services\Totals;
use App\Support\Seller;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Priced lines and GST totals, shared by quotations and invoices. */
trait HasLines
{
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class, 'document_id')
            ->where('document_type', self::LINE_TYPE)->orderBy('position');
    }

    /** The company or branch that bills. An issued invoice keeps the details it was issued with. */
    public function issuer(): array
    {
        return $this->getAttribute('seller') ?? Seller::of($this->branch_id ? Branch::find($this->branch_id) : null);
    }

    /** Replace all lines and recalculate every total on the server. */
    public function setLines(array $lines, int $discountPaise): void
    {
        $sameState = $this->issuer()['state_code'] === $this->place_of_supply;
        $result = Totals::compute($lines, $discountPaise, $sameState);

        $this->lines()->delete();
        foreach ($result['lines'] as $i => $line) {
            DocumentLine::create([...$line, 'document_type' => self::LINE_TYPE, 'document_id' => $this->id, 'position' => $i + 1]);
        }
        $this->fill($result['totals'])->save();
        $this->unsetRelation('lines');
    }
}
