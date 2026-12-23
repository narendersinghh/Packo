<?php

namespace App\Slots\Job;

use App\Http\Controllers\AssignmentController;
use App\Models\Move;
use App\Services\Assignments;

class Assignment
{
    public static function data(Move $move): array
    {
        $current = Assignments::current($move);

        return [...AssignmentController::forUser($current, auth()->user()->seesAll()), 'warnings' => Assignments::withReasons(Assignments::warnings($move, $current['vehicles'], $current['crew']))];
    }
}
