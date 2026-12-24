<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

abstract class Controller
{
    /** Days people really mean. A year typed with two digits arrives as the year 26, not 2026. */
    public const DAY = 'after_or_equal:2000-01-01|before:2100-01-01';

    /** The same for moments, which the database keeps only until January 2038. */
    public const MOMENT = 'after_or_equal:2000-01-01|before:2038-01-01';

    /** Ten to fifteen digits. */
    protected const PHONE = 'regex:/^(?=(?:\D*\d){10,15}\D*$)[0-9+\-\s()]{10,20}$/';

    protected const PHONE_WORDS = 'Enter a phone number with at least 10 digits.';

    /** The id must exist inside the current company. */
    protected function own(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('company_id', app(Tenant::class)->id());
    }

    /** Stop unless this user may see the lead that the record belongs to. */
    protected function allow(?Lead $lead): Lead
    {
        $user = auth()->user();
        abort_unless($lead && ($user->seesAll() || $lead->owner_id === $user->id), 403);

        return $lead;
    }

    /** Limit a query on lead-linked records to leads this user may see. */
    protected function visible(Builder $query): Builder
    {
        $user = auth()->user();

        return $user->seesAll() ? $query : $query->whereIn('lead_id', Lead::visibleTo($user)->select('id'));
    }

    protected function page(LengthAwarePaginator $p, callable $map): array
    {
        return ['data' => array_map($map, $p->items()), 'page' => $p->currentPage(), 'pages' => $p->lastPage(), 'total' => $p->total()];
    }

    protected function like(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }

    /** Spreadsheet programs run cells that start with these characters as formulas. */
    protected function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
