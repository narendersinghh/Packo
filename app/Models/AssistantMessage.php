<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistantMessage extends Record
{
    public function actions(): HasMany
    {
        return $this->hasMany(AssistantAction::class, 'message_id');
    }
}
