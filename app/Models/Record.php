<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Base for all business records. Controllers must only pass validated data to create/update. */
abstract class Record extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (self $model) {
            if ($model->isDirty('company_id')) {
                throw new \LogicException('A record cannot move to another company.');
            }
        });
    }
}
