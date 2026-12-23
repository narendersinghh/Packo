<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bot extends Record
{
    use Audited;

    /** Too long for the activity log. */
    protected $hidden = ['steps'];

    protected $casts = ['steps' => 'array', 'keywords' => 'array', 'active' => 'boolean'];

    public function runs(): HasMany
    {
        return $this->hasMany(BotRun::class);
    }
}
