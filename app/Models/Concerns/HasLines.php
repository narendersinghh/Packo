<?php

namespace App\Models\Concerns;

use App\Models\DocumentLine;
use App\Services\Totals;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Priced lines and GST totals, shared by quotations and invoices. */
trait HasLines
{
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class, 'document_id')
            ->where('document_type', self::LINE_TYPE)->orderBy('position');
    }

    /** Replace all lines and recalculate every total on the server. */
    public function setLines(array $lines, int $discountPaise): void
    {
        $sameState = app(Tenant::class)->company()->state_code === $this->place_of_supply;
        $result = Totals::compute($lines, $discountPaise, $sameState);

        $this->lines()->delete();
        foreach ($result['lines'] as $i => $line) {
            DocumentLine::create([...$line, 'document_type' => self::LINE_TYPE, 'document_id' => $this->id, 'position' => $i + 1]);
        }
        $this->fill($result['totals'])->save();
        $this->unsetRelation('lines');
    }
}
