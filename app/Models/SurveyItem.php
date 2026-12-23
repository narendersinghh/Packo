<?php

namespace App\Models;

class SurveyItem extends Record
{
    protected $casts = ['cft' => 'float', 'fragile' => 'boolean', 'dismantle' => 'boolean'];
}
